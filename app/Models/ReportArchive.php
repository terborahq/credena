<?php

namespace App\Models;

use App\Lib\AuditCsv;
use App\Lib\Input;
use App\Lib\ReportPdf;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

final class ReportArchive extends Store
{
    public const PAGE_SIZE = 25;
    private const PART_BYTES = 262144;

    public static function period(mixed $start, mixed $end): array
    {
        $start = Input::text($start, 'Start date', 10);
        $end = Input::text($end, 'End date', 10);
        return [
            Input::dateTime($start . 'T00:00', 'Start date'),
            Input::dateTime($end . 'T00:00', 'End date') + 86400,
        ];
    }

    public function page(int $page): array
    {
        $total = (int) $this->query('SELECT COUNT(*) FROM report_archive')->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE;
        $issues = $this->rows("SELECT * FROM report_archive ORDER BY issued_at DESC, version DESC, id DESC LIMIT $limit OFFSET $offset");
        return compact('issues', 'page', 'pages');
    }

    public function find(string $id): ?array
    {
        return $this->row('SELECT * FROM report_archive WHERE id = ?', [$id]);
    }

    public function successor(string $id): ?array
    {
        return $this->row('SELECT id, version FROM report_archive WHERE supersedes_id = ?', [$id]);
    }

    public function issue(string $tld, int $from, int $until, string $issuer, ?string $supersedes = null, ?string $reason = null): array
    {
        $tld = Domains::tld($tld);
        if ($tld === '' || $until <= $from || $until - $from > 366 * 86400 || $from % 86400 || $until % 86400) {
            throw new InvalidArgumentException('Choose a TLD and a UTC period of 1–366 days.');
        }
        $latest = $this->latest($tld, $from, $until);
        if ($latest && $supersedes === null) {
            return $latest;
        }
        if ($supersedes !== null && ($latest === null || $latest['id'] !== $supersedes || trim($reason ?? '') === '')) {
            throw new InvalidArgumentException('Choose the latest archived version and enter a correction reason.');
        }

        $issued = time();
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        // Collect both exports from a consistent read, then release it before rendering.
        $report = $this->transaction(function () use ($driver, $tld, $from, $until) {
            if ($driver === 'pgsql') {
                $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            return (new Reports($this->pdo))->collect($from, $until, $tld, [], '', null, audit: true);
        });
        $issue = [
            'id' => bin2hex(random_bytes(16)), 'tld' => $tld, 'period_from' => $from, 'period_until' => $until,
            'version' => $latest ? (int) $latest['version'] + 1 : 1, 'issued_at' => $issued, 'issuer' => $issuer,
            'supersedes_id' => $supersedes, 'correction_reason' => $reason,
            'finding_count' => count($report['findings']), 'sighting_count' => $report['sightingCount'],
            'observation_count' => $report['observationCount'],
        ];
        $scope = gmdate('Y-m-d', $from) . ' through ' . gmdate('Y-m-d', $until - 1) . ' (UTC)';
        $pdf = (new ReportPdf())->render($report, $scope, ['TLD .' . $tld], [], $until, $issue);
        $csv = AuditCsv::render($report, $issue);
        $issue += ['pdf_sha256' => hash('sha256', $pdf), 'csv_sha256' => hash('sha256', $csv)];

        try {
            $this->transaction(function () use ($issue, $pdf, $csv) {
                $columns = implode(', ', array_keys($issue));
                $params = implode(', ', array_fill(0, count($issue), '?'));
                $this->query("INSERT INTO report_archive ($columns) VALUES ($params)", array_values($issue));
                foreach (['pdf' => $pdf, 'csv' => $csv] as $format => $bytes) {
                    for ($offset = 0, $part = 0; $offset < strlen($bytes); $offset += self::PART_BYTES, $part++) {
                        $this->query('INSERT INTO report_archive_artifacts (archive_id, format, part, payload) VALUES (?, ?, ?, ?)',
                            [$issue['id'], $format, $part, base64_encode(substr($bytes, $offset, self::PART_BYTES))]);
                    }
                }
            });
        } catch (PDOException $error) {
            if (str_starts_with($error->getCode(), '23')
                && ($winner = $this->latest($tld, $from, $until))
                && (int) $winner['version'] >= $issue['version']) {
                if ($supersedes === null) {
                    return $winner;
                }
                throw new InvalidArgumentException('A newer version was issued. Review it before issuing a correction.');
            }
            throw $error;
        }
        return $issue;
    }

    /** @return resource */
    public function artifact(array $issue, string $format)
    {
        $rows = $this->query('SELECT payload FROM report_archive_artifacts WHERE archive_id = ? AND format = ? ORDER BY part',
            [$issue['id'], $format]);
        $stream = fopen('php://temp', 'w+b');
        $hash = hash_init('sha256');
        try {
            while (($payload = $rows->fetchColumn()) !== false) {
                $bytes = base64_decode($payload, true);
                if ($bytes === false || fwrite($stream, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException('Could not read the archived report.');
                }
                hash_update($hash, $bytes);
            }
            if (!hash_equals($issue[$format . '_sha256'], hash_final($hash))) {
                throw new RuntimeException('Archived report integrity check failed.');
            }
            rewind($stream);
            return $stream;
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    private function latest(string $tld, int $from, int $until): ?array
    {
        return $this->row('SELECT * FROM report_archive WHERE tld = ? AND period_from = ? AND period_until = ?
            ORDER BY version DESC LIMIT 1', [$tld, $from, $until]);
    }
}
