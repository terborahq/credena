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

use App\Lib\AuditCsv;
use App\Lib\Input;
use App\Lib\ReportMetadata;
use App\Lib\ReportPdf;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

final class ReportArchive extends Store
{
    public const PAGE_SIZE = 25;
    private const PART_BYTES = 262144;
    private const WITH_ANNOTATIONS = 'SELECT a.*, n.registrar_iana_id, n.signature_name, n.signature_role, n.signature_contact, n.period_note
        FROM report_archive a LEFT JOIN report_archive_annotations n ON n.archive_id = a.id';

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
        return $this->row(self::WITH_ANNOTATIONS . ' WHERE a.id = ?', [$id]);
    }

    public function successor(string $id): ?array
    {
        return $this->row('SELECT id, version FROM report_archive WHERE supersedes_id = ?', [$id]);
    }

    public function issue(?string $tld, int $from, int $until, string $issuer, ?string $supersedes = null, ?string $reason = null,
        array $metadata = []): array
    {
        $workspace = $tld === null;
        $tld = Domains::tld($tld);
        if ((!$workspace && $tld === '') || $until <= $from || $until - $from > 366 * 86400 || $from % 86400 || $until % 86400) {
            throw new InvalidArgumentException('Choose a valid scope and a UTC period of 1–366 days.');
        }
        $latest = $this->latest($tld, $from, $until);
        if ($latest && $supersedes === null) {
            return $latest;
        }
        if ($supersedes !== null && ($latest === null || $latest['id'] !== $supersedes || trim($reason ?? '') === '')) {
            throw new InvalidArgumentException('Choose the latest archived version and enter a correction reason.');
        }

        $issued = time();
        $report = (new Reports($this->pdo))->auditPeriod($from, $until, $tld);
        $issue = [
            'id' => bin2hex(random_bytes(16)), 'tld' => $tld, 'period_from' => $from, 'period_until' => $until,
            'version' => $latest ? (int) $latest['version'] + 1 : 1, 'issued_at' => $issued, 'issuer' => $issuer,
            'supersedes_id' => $supersedes, 'correction_reason' => $reason,
            'finding_count' => count($report['findings']), 'sighting_count' => $report['sightingCount'],
            'observation_count' => $report['observationCount'],
        ];
        $metadata = array_intersect_key($metadata, ReportMetadata::LABELS);
        $label = $tld === '' ? 'Workspace' : 'TLD .' . $tld;
        $pdf = (new ReportPdf())->render($report, Reports::periodLabel($from, $until), [$label], [], $until, $issue + $metadata);
        $csv = AuditCsv::render($report, $issue + $metadata);
        $issue += ['pdf_sha256' => hash('sha256', $pdf), 'csv_sha256' => hash('sha256', $csv)];

        try {
            $this->transaction(function () use ($issue, $metadata, $pdf, $csv) {
                $columns = implode(', ', array_keys($issue));
                $params = implode(', ', array_fill(0, count($issue), '?'));
                $this->query("INSERT INTO report_archive ($columns) VALUES ($params)", array_values($issue));
                if ($metadata) {
                    $this->query('INSERT INTO report_archive_annotations
                        (archive_id, registrar_iana_id, signature_name, signature_role, signature_contact, period_note) VALUES (?, ?, ?, ?, ?, ?)',
                        [$issue['id'], $metadata['registrar_iana_id'] ?? null, $metadata['signature_name'] ?? null,
                            $metadata['signature_role'] ?? null, $metadata['signature_contact'] ?? null, $metadata['period_note'] ?? null]);
                }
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
        return $issue + $metadata;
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
        return $this->row(self::WITH_ANNOTATIONS . ' WHERE a.tld = ? AND a.period_from = ? AND a.period_until = ?
            ORDER BY a.version DESC LIMIT 1', [$tld, $from, $until]);
    }
}
