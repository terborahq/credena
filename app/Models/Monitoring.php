<?php

/*
 * Credena
 *
 * Copyright (c) 2026 Association NAMINGO
 * Copyright (c) 2026 Credena contributors
 *
 * Licensed under the GNU Affero General Public License v3.0.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: AGPL-3.0-only
 */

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
        'registry_axfr' => 'AXFR zone access',
    ];
    public const PAGE_SIZE = 50;
    private const CSV_BATCH_SIZE = 100;
    private const DETAIL_FIELDS = ['tld', 'registrar_iana_id', 'status'];

    public function settings(): ?array
    {
        try {
            return $this->row("SELECT CASE WHEN s.source IS NULL AND a.id IS NOT NULL THEN 'registry_axfr' ELSE s.source END AS source,
                s.registry_tlds, s.revision, a.server_ip AS axfr_ip, a.zones AS axfr_zones,
                COALESCE(ax.refreshed_at, a.refreshed_at) AS axfr_refreshed_at,
                ax.refresh_pending AS axfr_pending, ax.cache_id AS axfr_cache_id,
                c.email AS czds_email, cz.refreshed_at AS czds_refreshed_at,
                cz.refresh_pending AS czds_pending, cz.cache_id AS czds_cache_id,
                EXISTS (SELECT 1 FROM monitored_domains WHERE source = 'registrar_csv') AS csv_available
                FROM monitoring_settings s LEFT JOIN monitoring_axfr a ON a.id = s.id
                LEFT JOIN monitoring_czds c ON c.id = s.id
                LEFT JOIN monitoring_zone_cache ax ON ax.source_name = 'registry_axfr'
                LEFT JOIN monitoring_zone_cache cz ON cz.source_name = 'registry_czds' WHERE s.id = 1");
        } catch (PDOException $error) {
            $missingTable = in_array($error->getCode(), ['42S02', '42P01'], true)
                || ($error->getCode() === 'HY000' && preg_match('/no such table: monitoring_(settings|axfr|czds|zone_cache)\b/', $error->getMessage()));
            if (!$missingTable) {
                throw $error;
            }
            return null;
        }
    }

    public function page(string $search, int $page): array
    {
        $source = $this->settings()['source'] ?? null;
        $from = self::inventoryFrom($source);
        $where = $search === '' ? '' : ' WHERE d.domain LIKE ?';
        $params = $search === '' ? [] : ['%' . $search . '%'];
        $total = (int) $this->query('SELECT COUNT(*)' . $from . $where, $params)->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($page, $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE;
        $axfr = $source === 'registry_axfr';
        $details = $axfr ? '' : ' LEFT JOIN monitored_domain_details m ON m.source = d.source AND m.domain = d.domain';
        $fields = $axfr ? 'd.tld, NULL AS registrar_iana_id, NULL AS status' : 'm.tld, m.registrar_iana_id, m.status';
        $domains = $this->rows('SELECT d.domain, ' . $fields
            . $from . $details . $where . " ORDER BY d.domain LIMIT $limit OFFSET $offset", $params);
        if ($source === 'registry_czds') {
            foreach ($domains as &$domain) {
                $domain['tld'] = self::domainTld($domain['domain']);
            }
            unset($domain);
        }
        return compact('domains', 'total', 'page', 'pages', 'offset');
    }

    public function inventoryBatch(int $revision, string $after, int $limit): array
    {
        return $this->query('SELECT d.domain' . $this->activeInventoryFrom() . '
            WHERE s.revision = ? AND d.domain > ? ORDER BY d.domain LIMIT ' . $limit, [$revision, $after])->fetchAll(PDO::FETCH_COLUMN);
    }

    public function inventoryNames(?int $revision = null): iterable
    {
        $where = $revision === null ? '' : ' WHERE s.revision = ?';
        $statement = $this->query('SELECT d.domain' . $this->activeInventoryFrom() . $where . ' ORDER BY d.domain',
            $revision === null ? [] : [$revision]);
        while (($domain = $statement->fetchColumn()) !== false) {
            yield $domain;
        }
    }

    public function matchingDomains(int $revision, array $candidates): array
    {
        $matches = [];
        $from = $this->activeInventoryFrom();
        foreach (array_chunk($candidates, 250) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->query("SELECT d.domain $from
                WHERE s.revision = ? AND d.domain IN ($in)", [$revision, ...$chunk])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $domain) {
                $matches[$domain] = true;
            }
        }
        return $matches;
    }

    public function inventoryCount(int $revision): int
    {
        return (int) $this->query('SELECT COUNT(*)' . $this->activeInventoryFrom() . ' WHERE s.revision = ?', [$revision])->fetchColumn();
    }

    public function inventoryScope(int $revision): ?string
    {
        $first = $this->inventoryBatch($revision, '', 1)[0] ?? null;
        if ($first === null) {
            return null;
        }
        $tld = substr($first, strrpos($first, '.') + 1);
        $anotherTld = $this->query('SELECT 1' . $this->activeInventoryFrom() . '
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

    public function selectSource(string $source, int $revision): void
    {
        $this->updateSettings('source = ?', [$source], $revision);
    }

    public function configureAxfr(string $server, string $zones, int $revision): void
    {
        $this->transaction(function () use ($server, $zones, $revision) {
            // NULL with an AXFR configuration selects its inventory under the legacy source constraint.
            $this->updateSettings('source = NULL', [], $revision);
            if ($this->row('SELECT id FROM monitoring_axfr WHERE id = 1')) {
                $this->query('UPDATE monitoring_axfr SET server_ip = ?, zones = ? WHERE id = 1', [$server, $zones]);
            } else {
                $this->query('INSERT INTO monitoring_axfr (id, server_ip, zones, fingerprint, refreshed_at) VALUES (1, ?, ?, ?, 0)',
                    [$server, $zones, '']);
            }
            $this->queueZoneRefresh('registry_axfr');
        });
    }

    public function czdsCredentials(): ?array
    {
        return $this->row('SELECT email, password_ciphertext FROM monitoring_czds WHERE id = 1');
    }

    public function configureCzds(string $tlds, string $email, ?string $ciphertext, int $revision): void
    {
        $this->transaction(function () use ($tlds, $email, $ciphertext, $revision) {
            $this->updateSettings('source = ?, registry_tlds = ?', ['registry_czds', $tlds], $revision);
            $saved = $this->czdsCredentials();
            if ($ciphertext === null) {
                if ($saved === null || $saved['email'] !== $email) {
                    throw new InvalidArgumentException('Enter the password for this CZDS account.');
                }
            } elseif ($saved === null) {
                $this->query('INSERT INTO monitoring_czds (id, email, password_ciphertext) VALUES (1, ?, ?)', [$email, $ciphertext]);
            } else {
                $this->query('UPDATE monitoring_czds SET email = ?, password_ciphertext = ? WHERE id = 1', [$email, $ciphertext]);
            }
            $this->queueZoneRefresh('registry_czds');
        });
    }

    private function queueZoneRefresh(string $source): void
    {
        $this->query('UPDATE monitoring_zone_cache SET refresh_pending = 1 WHERE source_name = ?', [$source]);
    }

    public function replaceZoneInventory(string $source, int $revision, string $cacheId, string $fingerprint, iterable $domains): int
    {
        return $this->transaction(function () use ($source, $revision, $cacheId, $fingerprint, $domains) {
            $this->query('UPDATE monitoring_settings SET revision = revision WHERE id = 1 AND revision = ?', [$revision]);
            $settings = $this->settings();
            if ($settings === null || $settings['source'] !== $source || (int) $settings['revision'] !== $revision) {
                throw new InvalidArgumentException('Monitoring settings changed. Review the current settings and try again.');
            }
            $cache = $this->row('SELECT fingerprint FROM monitoring_zone_cache WHERE source_name = ?', [$source]);
            $axfr = $source === 'registry_axfr';
            if (($cache['fingerprint'] ?? null) !== $fingerprint) {
                if ($axfr) {
                    $this->query('DELETE FROM monitoring_axfr_domains');
                } else {
                    $this->query('DELETE FROM monitored_domains WHERE source = ?', [$source]);
                }
                $batch = [];
                foreach ($domains as $domain) {
                    $batch[] = $domain;
                    if (count($batch) === self::CSV_BATCH_SIZE) {
                        $this->insertZoneBatch($source, $batch);
                        $batch = [];
                    }
                }
                if ($batch) {
                    $this->insertZoneBatch($source, $batch);
                }
                $this->query('UPDATE monitoring_settings SET revision = revision + 1 WHERE id = 1');
                $revision++;
            }
            $now = time();
            if ($axfr) {
                $this->query('UPDATE monitoring_axfr SET fingerprint = ?, refreshed_at = ? WHERE id = 1', [$fingerprint, $now]);
            }
            $this->query('DELETE FROM monitoring_zone_cache WHERE source_name = ?', [$source]);
            $this->query('INSERT INTO monitoring_zone_cache (source_name, cache_id, fingerprint, refreshed_at) VALUES (?, ?, ?, ?)',
                [$source, $cacheId, $fingerprint, $now]);
            return $this->inventoryCount($revision);
        });
    }

    private function insertZoneBatch(string $source, array $batch): void
    {
        $axfr = $source === 'registry_axfr';
        $table = $axfr ? 'monitoring_axfr_domains' : 'monitored_domains';
        $columns = $axfr ? 'domain, tld' : 'source, domain';
        $params = [];
        foreach ($batch as $domain) {
            array_push($params, ...($axfr ? [$domain, self::domainTld($domain)] : [$source, $domain]));
        }
        $values = implode(',', array_fill(0, count($batch), '(?,?)'));
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $keys = $axfr ? 'domain' : 'source, domain';
        $ignore = $mysql ? " ON DUPLICATE KEY UPDATE domain = $table.domain" : " ON CONFLICT ($keys) DO NOTHING";
        $this->query("INSERT INTO $table ($columns) VALUES $values" . $ignore, $params);
    }

    private static function domainTld(string $domain): string
    {
        return substr($domain, strrpos($domain, '.') + 1);
    }

    private function activeInventoryFrom(): string
    {
        return self::inventoryFrom($this->settings()['source'] ?? null);
    }

    private static function inventoryFrom(?string $source): string
    {
        return $source === 'registry_axfr'
            ? ' FROM monitoring_axfr_domains d JOIN monitoring_settings s ON s.id = 1 AND s.source IS NULL'
            : ' FROM monitored_domains d JOIN monitoring_settings s ON s.id = 1 AND s.source = d.source';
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
