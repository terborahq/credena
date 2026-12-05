<?php

namespace App\Models;

use App\Monitoring\RunCoverage;
use InvalidArgumentException;
use PDO;
use PDOException;

final class Monitoring extends Store
{
    public const SOURCES = [
        'registrar_csv' => 'CSV inventory',
        'registrar_api' => 'Registrar JSON API',
        'registry_czds' => 'Registry CZDS',
    ];
    public const PAGE_SIZE = 50;
    private const CSV_BATCH_SIZE = 100;
    private const DETAIL_FIELDS = ['tld', 'registrar_iana_id', 'status'];

    public function settings(): ?array
    {
        try {
            return $this->row("SELECT source, registry_tlds, revision,
                EXISTS (SELECT 1 FROM monitored_domains WHERE source = 'registrar_csv') AS csv_available
                FROM monitoring_settings WHERE id = 1");
        } catch (PDOException $error) {
            $missingTable = in_array($error->getCode(), ['42S02', '42P01'], true)
                || ($error->getCode() === 'HY000' && str_contains($error->getMessage(), 'no such table: monitoring_settings'));
            if (!$missingTable) {
                throw $error;
            }
            return null;
        }
    }

    public function page(string $search, int $page): array
    {
        $from = ' FROM monitored_domains d JOIN monitoring_settings s ON s.id = 1 AND s.source = d.source';
        $where = $search === '' ? '' : ' WHERE d.domain LIKE ?';
        $params = $search === '' ? [] : ['%' . $search . '%'];
        $total = (int) $this->query('SELECT COUNT(*)' . $from . $where, $params)->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE;
        $details = ' LEFT JOIN monitored_domain_details m ON m.source = d.source AND m.domain = d.domain';
        $domains = $this->rows('SELECT d.domain, m.tld, m.registrar_iana_id, m.status'
            . $from . $details . $where . " ORDER BY d.domain LIMIT $limit OFFSET $offset", $params);
        return compact('domains', 'total', 'page', 'pages', 'offset');
    }

    public function inventoryBatch(int $revision, string $after, int $limit): array
    {
        return $this->query('SELECT d.domain FROM monitored_domains d JOIN monitoring_settings s ON s.id = 1 AND s.source = d.source
            WHERE s.revision = ? AND d.domain > ? ORDER BY d.domain LIMIT ' . $limit, [$revision, $after])->fetchAll(PDO::FETCH_COLUMN);
    }

    public function matchingDomains(int $revision, array $candidates): array
    {
        $matches = [];
        foreach (array_chunk($candidates, 250) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->query("SELECT d.domain FROM monitored_domains d
                JOIN monitoring_settings s ON s.id = 1 AND s.source = d.source
                WHERE s.revision = ? AND d.domain IN ($in)", [$revision, ...$chunk])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $domain) {
                $matches[$domain] = true;
            }
        }
        return $matches;
    }

    public function inventoryCount(int $revision): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM monitored_domains d
            JOIN monitoring_settings s ON s.id = 1 AND s.source = d.source WHERE s.revision = ?', [$revision])->fetchColumn();
    }

    public function inventoryScope(int $revision): ?string
    {
        $first = $this->inventoryBatch($revision, '', 1)[0] ?? null;
        if ($first === null) {
            return null;
        }
        $tld = substr($first, strrpos($first, '.') + 1);
        $anotherTld = $this->query('SELECT 1 FROM monitored_domains d
            JOIN monitoring_settings s ON s.id = 1 AND s.source = d.source
            WHERE s.revision = ? AND d.domain NOT LIKE ? LIMIT 1', [$revision, '%.' . $tld])->fetchColumn();
        return $anotherTld === false ? $tld : 'workspace';
    }

    public function startRun(string $key, string $feed, string $scope = 'workspace'): int
    {
        return $this->insert('monitoring_runs', [
            'run_key' => $key, 'source_name' => $feed, 'scope_name' => $scope, 'status' => 'running', 'started_at' => time(),
        ]);
    }

    public function updateRun(int $id, int $reviewed, int $failed, string $status = 'running', ?string $detail = null): void
    {
        $this->query('UPDATE monitoring_runs SET domains_reviewed = ?, domains_failed = ?, status = ?, finished_at = ?, details = ? WHERE id = ?',
            [$reviewed, $failed, $status, $status === 'running' ? null : time(), $detail, $id]);
    }

    public function finishRun(int $id, int $reviewed, int $failed, string $status, ?string $detail, ?RunCoverage $coverage): void
    {
        $this->transaction(function () use ($id, $reviewed, $failed, $status, $detail, $coverage) {
            if ($coverage !== null) {
                (new Coverage($this->pdo))->saveRun($id, $coverage);
            }
            $this->updateRun($id, $reviewed, $failed, $status, $detail);
        });
    }

    public function latestRun(string $feedKey): ?array
    {
        return $this->row('SELECT status, started_at, finished_at, domains_reviewed, domains_failed, details
            FROM monitoring_runs WHERE run_key LIKE ? ORDER BY id DESC LIMIT 1', ['worker:' . $feedKey . ':%']);
    }

    public function selectSource(string $source, ?string $tlds, int $revision): void
    {
        if ($source === 'registry_czds') {
            $this->updateSettings('source = ?, registry_tlds = ?', [$source, $tlds], $revision);
            return;
        }
        $this->updateSettings('source = ?', [$source], $revision);
    }

    public function mergeCsv(iterable $records, int $revision): int
    {
        return $this->transaction(function () use ($records, $revision) {
            $source = 'registrar_csv';
            $this->updateSettings('source = ?', [$source], $revision);
            $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            $batch = [];
            foreach ($records as $record) {
                $domain = $record['domain'];
                unset($record['domain']);
                // Group duplicates so PostgreSQL updates each key at most once per statement.
                $batch[$domain] = ($batch[$domain] ?? []) + array_filter($record, static fn($value) => $value !== null);
                if (count($batch) === self::CSV_BATCH_SIZE) {
                    $this->mergeCsvBatch($source, $batch, $mysql);
                    $batch = [];
                }
            }
            if ($batch) {
                $this->mergeCsvBatch($source, $batch, $mysql);
            }
            return (int) $this->query('SELECT COUNT(*) FROM monitored_domains WHERE source = ?', [$source])->fetchColumn();
        });
    }

    private function mergeCsvBatch(string $source, array $batch, bool $mysql): void
    {
        $domains = $details = [];
        foreach ($batch as $domain => $fields) {
            array_push($domains, $source, $domain);
            if ($fields) {
                array_push($details, $source, $domain, $fields['tld'] ?? null, $fields['registrar_iana_id'] ?? null, $fields['status'] ?? null);
            }
        }
        $values = implode(',', array_fill(0, count($batch), '(?,?)'));
        $ignoreDuplicate = $mysql ? ' ON DUPLICATE KEY UPDATE domain = monitored_domains.domain' : ' ON CONFLICT (source, domain) DO NOTHING';
        $this->query("INSERT INTO monitored_domains (source, domain) VALUES $values" . $ignoreDuplicate, $domains);
        if (!$details) {
            return;
        }

        $values = implode(',', array_fill(0, intdiv(count($details), 5), '(?,?,?,?,?)'));
        $updates = array_map(static function (string $field) use ($mysql): string {
            $incoming = $mysql ? "VALUES($field)" : "excluded.$field";
            return "$field = COALESCE(monitored_domain_details.$field, $incoming)";
        }, self::DETAIL_FIELDS);
        $conflict = $mysql ? ' ON DUPLICATE KEY UPDATE ' : ' ON CONFLICT (source, domain) DO UPDATE SET ';
        $this->query("INSERT INTO monitored_domain_details (source, domain, tld, registrar_iana_id, status) VALUES $values"
            . $conflict . implode(', ', $updates), $details);
    }

    private function updateSettings(string $assignments, array $params, int $revision): void
    {
        if (!$this->query("UPDATE monitoring_settings SET $assignments, revision = revision + 1 WHERE id = 1 AND revision = ?",
            [...$params, $revision])->rowCount()) {
            throw new InvalidArgumentException('Monitoring settings changed. Review the current settings and try again.');
        }
    }
}
