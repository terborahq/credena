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

namespace App\Lib;

final class AuditCsv
{
    public static function render(array $report, array $issue): string
    {
        $stream = fopen('php://temp', 'w+b');
        try {
            $write = static function (array $row) use ($stream): void {
                // Protect spreadsheet users from formulas in names, notes and source labels.
                foreach ($row as &$value) {
                    $value = self::safeCell($value);
                }
                unset($value);
                fputcsv($stream, array_pad($row, 12, ''), ',', '"', '');
            };
            $write(['Type', 'Domain', 'Category', 'Case', 'Record', 'Monitoring run', 'Source', 'Time UTC',
                'End UTC', 'Status', 'Outcome', 'Value or detail']);
            $scope = isset($issue['tld']) && $issue['tld'] !== '' ? ['TLD' => $issue['tld']] : ['Scope' => $issue['scope'] ?? 'Workspace'];
            $version = isset($issue['id']) ? [
                'Archive ID' => $issue['id'], 'Version' => $issue['version'],
                'Supersedes archive' => $issue['supersedes_id'], 'Correction reason' => $issue['correction_reason'],
            ] : [];
            $coverage = $report['coverage'];
            $checks = $coverage === null ? [] : [
                'Monitoring runs in scope' => $coverage['runs'], 'Unique domains checked' => $coverage['unique_checked'],
                'Successful checks' => $coverage['reviewed'], 'Failed checks' => $coverage['failed'],
                'Skipped checks' => $coverage['skipped'], 'Aggregate-only runs' => $coverage['legacy_runs'],
            ];
            foreach ($scope + [
                'From UTC' => gmdate('Y-m-d', $issue['period_from']),
                'Through UTC' => gmdate('Y-m-d', $issue['period_until'] - 1),
                'Issued UTC' => self::date($issue['issued_at']), 'Issued by' => $issue['issuer'],
            ] + $version + [
                'Unique findings' => count($report['findings']), 'Sighting records observed' => $report['sightingCount'],
                'Recorded feed-run observations' => $report['observationCount'], 'Actions in period' => $report['actionCount'],
                'Cases in scope' => count($report['cases']),
            ] + $checks as $label => $value) {
                $write(['Summary', '', '', '', $label, '', '', '', '', '', '', $value]);
            }
            foreach (array_intersect_key(ReportMetadata::LABELS, $issue) as $field => $label) {
                if (isset($issue[$field])) {
                    $write(['Summary', '', '', '', $label, '', '', '', '', '', '', $issue[$field]]);
                }
            }
            $write(['Method', '', '', '', 'Finding key', '', '', '', '', '', '',
                'One finding per domain and category with a discovery or sighting in the period. A feed-run observation is one recorded positive detection in one run.']);
            foreach ($coverage['by_tld'] ?? [] as $tld => $row) {
                foreach ($row as $label => $value) {
                    $write(['Coverage', '.' . $tld, '', '', $label, '', '', '', '', '', '', $value]);
                }
            }
            foreach ($coverage['methodology'] ?? [] as $category => $method) {
                $write(['Method', '', $category, '', '', '', '', '', '', '', '', $method]);
            }
            foreach ($report['runs'] as $run) {
                $write(['Run', '', '', '', '', $run['run_key'], $run['source_name'], self::date($run['started_at']),
                    self::date($run['finished_at']), $run['status'], '', 'Successful checks ' . $run['reviewed'] . ', failed checks ' . $run['failed']]);
            }
            foreach ($report['findings'] as $key => $finding) {
                $write(['Finding', $finding['domain'], $finding['category'], '', $key]);
                foreach ($finding['cases'] as $reference) {
                    $write(['Finding case', $finding['domain'], $finding['category'], $reference, $key]);
                }
            }
            foreach ($report['cases'] as $case) {
                foreach ($case['domains'] as $domain) {
                    $write(['Case domain', $domain['domain'], $case['category'], $case['reference'], '', '', $case['source'],
                        self::date($case['discovered_at']), '', $case['status'], $domain['disposition']]);
                    foreach ($domain['sightings'] as $sighting) {
                        $details = implode(' / ', array_filter([$sighting['source_reference'], $sighting['observed_url'],
                            $sighting['cleared_at'] === null ? null : 'Cleared UTC ' . self::date($sighting['cleared_at'])]));
                        $write(['Sighting', $domain['domain'], $case['category'], $case['reference'], $sighting['id'],
                            $sighting['legacy_run_key'], $sighting['source_name'], self::date($sighting['first_seen_at']),
                            self::date($sighting['last_seen_at']), $sighting['seen_in_period'] ? 'Seen in period' : 'Delisting only', '', $details]);
                        foreach ($sighting['observations'] as $observation) {
                            $write(['Observation', $domain['domain'], $case['category'], $case['reference'], $sighting['id'],
                                $observation['run_key'], $sighting['source_name'], self::date($observation['observed_at']), '', $observation['status']]);
                        }
                    }
                }
                foreach ($case['actions'] as $action) {
                    $target = $case['domains'][$action['domain_id']]['domain'] ?? '';
                    $write(['Action', $target, $case['category'], $case['reference'], $action['id'], '', '',
                        self::date($action['occurred_at']), '', $action['action_type'], $action['outcome'], $action['detail']]);
                    $details = CaseAction::auditDetails($action);
                    if (isset($action['username'])) {
                        $details['Recorded by'] = $action['username'];
                    }
                    foreach ($details as $field => $value) {
                        $write(['Action detail', $target, $case['category'], $case['reference'], $action['id'], '', $field,
                            self::date($action['occurred_at']), '', '', '', $value]);
                    }
                }
            }
            rewind($stream);
            return stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private static function date(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    public static function safeCell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[\x00-\x20]*[=+@-]/', $value) ? "'" . $value : $value;
    }
}
