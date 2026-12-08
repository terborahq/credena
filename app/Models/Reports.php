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

use PDO;

final class Reports extends Store
{
    public static function periodLabel(int $from, int $until): string
    {
        return gmdate('Y-m-d', $from) . ' through ' . gmdate('Y-m-d', $until - 1) . ' (UTC)';
    }

    public function auditPeriod(int $from, int $until, string $tld = '', ?int $assignee = null): array
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        return $this->transaction(function () use ($driver, $from, $until, $tld, $assignee) {
            if ($driver === 'pgsql') {
                $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            return $this->collect($from, $until, $tld, [], '', $assignee, audit: true);
        });
    }

    public function periodCaseTlds(int $from, int $until): array
    {
        [$window, $dates] = self::periodWindow($from, $until, true);
        return $this->query('SELECT DISTINCT d.tld FROM abuse_cases c JOIN case_domains d ON d.case_id = c.id WHERE ' . $window,
            [$from, $until, $from, $until, ...$dates])->fetchAll(PDO::FETCH_COLUMN);
    }

    public function collect(?int $from, ?int $until, string $tld, array $domains, string $status, ?int $assignee, bool $audit = false): array
    {
        $filters = [];
        $params = [];
        if ($from === null) {
            $filters[] = "c.status IN ('open','pending')";
        } else {
            [$window, $dates, $sightingWindow] = self::periodWindow($from, $until, $audit);
            $filters[] = $window;
            $params = [$from, $until, $from, $until, ...$dates];
        }
        if ($status !== '') {
            $filters[] = 'c.status = ?';
            $params[] = $status;
        }
        if ($assignee === 0) {
            $filters[] = 'c.assigned_to IS NULL';
        } elseif ($assignee !== null) {
            $filters[] = 'c.assigned_to = ?';
            $params[] = $assignee;
        }
        if ($tld !== '') {
            $filters[] = 'd.tld = ?';
            $params[] = $tld;
        }
        if ($domains) {
            $filters[] = 'd.domain IN (' . self::placeholders($domains) . ')';
            array_push($params, ...$domains);
        }

        $rows = $this->rows('SELECT c.id, c.reference, c.category, c.priority, c.status, ' . CaseStore::SOURCE_SQL . ' AS source,
                c.discovered_at, c.updated_at, c.closed_at, u.username AS assignee,
                d.id AS domain_id, d.domain, d.disposition
            FROM abuse_cases c JOIN case_domains d ON d.case_id = c.id
            LEFT JOIN users u ON u.id = c.assigned_to
            WHERE ' . implode(' AND ', $filters) . ' ORDER BY c.discovered_at DESC, c.id DESC, d.domain', $params);

        $cases = $domainIds = $domainNames = $categories = $months = [];
        $statuses = array_fill_keys(array_keys(Catalog::STATUSES), 0);
        foreach ($rows as $row) {
            $id = $row['id'];
            $domainId = $row['domain_id'];
            if (!isset($cases[$id])) {
                $cases[$id] = $row + ['domains' => [], 'actions' => []];
                $statuses[$row['status']]++;
                $categories[$row['category']] = ($categories[$row['category']] ?? 0) + 1;
                if ($from !== null && $row['discovered_at'] >= $from && $row['discovered_at'] < $until) {
                    $month = gmdate('Y-m', $row['discovered_at']);
                    $months[$month] = ($months[$month] ?? 0) + 1;
                }
            }
            $cases[$id]['domains'][$domainId] = [
                'domain' => $row['domain'], 'disposition' => $row['disposition'], 'sightings' => [], 'snapshot' => null,
            ];
            $domainIds[$domainId] = $id;
            $domainNames[$row['domain']] = true;
        }

        foreach (array_chunk(array_keys($domainIds), 200) as $ids) {
            $in = self::placeholders($ids);
            $sightings = $this->rows("SELECT f.id, f.case_domain_id, f.source_name, f.source_reference, f.first_seen_at, f.last_seen_at,
                f.cleared_at, e.observed_url, r.run_key
                FROM domain_detections f LEFT JOIN monitoring_evidence e ON e.detection_id = f.id
                LEFT JOIN monitoring_runs r ON r.id = f.run_id WHERE f.case_domain_id IN ($in)"
                . ($from === null ? '' : " AND ($sightingWindow)")
                . ' ORDER BY f.first_seen_at, f.id', $from === null ? $ids : [...$ids, ...$dates]);
            $observations = $audit ? $this->observations($in, $ids, $from, $until) : [];
            foreach ($sightings as $row) {
                $domainId = $row['case_domain_id'];
                if ($audit) {
                    $row['observations'] = $observations[$row['id']] ?? [];
                    $row['seen_in_period'] = $row['observations'] !== [] || self::inPeriod($row['first_seen_at'], $from, $until)
                        || self::inPeriod($row['last_seen_at'], $from, $until);
                    $row['legacy_run_key'] = $row['observations'] === [] && self::inPeriod($row['last_seen_at'], $from, $until)
                        ? $row['run_key'] : null;
                }
                $cases[$domainIds[$domainId]]['domains'][$domainId]['sightings'][] = $row;
            }

            $snapshots = $this->rows("SELECT s.case_domain_id, s.captured_at, s.registrar, s.hosting_provider,
                    s.ip_details, s.domain_statuses, s.registration_dates, s.registration_source
                FROM domain_snapshots s WHERE s.case_domain_id IN ($in) AND s.id = (
                    SELECT latest.id FROM domain_snapshots latest WHERE latest.case_domain_id = s.case_domain_id"
                . ($until === null ? '' : ' AND latest.captured_at < ?')
                . ' ORDER BY latest.captured_at DESC, latest.id DESC LIMIT 1)', $until === null ? $ids : [...$ids, $until]);
            foreach ($snapshots as $row) {
                $domainId = $row['case_domain_id'];
                $cases[$domainIds[$domainId]]['domains'][$domainId]['snapshot'] = $row;
            }
        }

        $actionsByType = $actionOutcomes = [];
        foreach (array_chunk(array_keys($cases), 200) as $ids) {
            $actions = $this->rows("SELECT e.id, e.case_id, e.domain_id, e.action_type, e.outcome, e.detail, e.occurred_at, u.username, a.*
                FROM case_events e LEFT JOIN case_action_details a ON a.event_id = e.id LEFT JOIN users u ON u.id = e.actor_id
                WHERE e.event_type = 'action' AND e.case_id IN (" . self::placeholders($ids) . ')'
                . ($from === null ? '' : ' AND e.occurred_at >= ? AND e.occurred_at < ?')
                . ' ORDER BY e.occurred_at, e.id', $from === null ? $ids : [...$ids, $from, $until]);
            foreach ($actions as $row) {
                $id = $row['case_id'];
                $domainId = $row['domain_id'];
                if ($domainId === null || isset($cases[$id]['domains'][$domainId])) {
                    $cases[$id]['actions'][] = $row;
                    $type = $row['action_type'];
                    $outcome = $row['outcome'];
                    $actionsByType[$type] = ($actionsByType[$type] ?? 0) + 1;
                    $actionOutcomes[$outcome] = ($actionOutcomes[$outcome] ?? 0) + 1;
                }
            }
        }

        ksort($months);
        arsort($categories);
        $coverage = $from !== null && !$domains && $assignee === null && $status === ''
            ? (new Statistics($this->pdo))->monitoringCoverage($from, $until, $tld)
            : null;
        arsort($actionsByType);
        $report = compact('cases', 'statuses', 'categories', 'months', 'coverage', 'actionsByType', 'actionOutcomes') + [
            'actionCount' => array_sum($actionsByType), 'domainCount' => count($domainNames),
        ];
        return $audit ? $report + $this->auditSummary($cases, $from, $until, $tld, $coverage !== null) : $report;
    }

    private const AUDIT_WINDOW = '(f.first_seen_at >= ? AND f.first_seen_at < ?)
        OR (f.last_seen_at >= ? AND f.last_seen_at < ?)
        OR (f.cleared_at >= ? AND f.cleared_at < ?)
        OR EXISTS (SELECT 1 FROM monitoring_observations o
            WHERE o.detection_id = f.id AND o.observed_at >= ? AND o.observed_at < ?)';

    private static function periodWindow(int $from, int $until, bool $audit): array
    {
        $sightings = $audit ? self::AUDIT_WINDOW : 'f.first_seen_at < ? AND (f.last_seen_at >= ? OR f.cleared_at >= ?)';
        $cases = "(c.discovered_at >= ? AND c.discovered_at < ?
            OR EXISTS (SELECT 1 FROM case_events e WHERE e.case_id = c.id AND e.event_type = 'action'
                AND (e.domain_id IS NULL OR e.domain_id = d.id) AND e.occurred_at >= ? AND e.occurred_at < ?)
            OR EXISTS (SELECT 1 FROM domain_detections f WHERE f.case_domain_id = d.id AND ($sightings)))";
        $dates = $audit ? array_merge(...array_fill(0, 4, [$from, $until])) : [$until, $from, $from];
        return [$cases, $dates, $sightings];
    }

    private function observations(string $placeholders, array $ids, int $from, int $until): array
    {
        $byDetection = [];
        $rows = $this->query("SELECT o.detection_id, o.observed_at, r.run_key, r.status
            FROM monitoring_observations o JOIN domain_detections f ON f.id = o.detection_id
            JOIN monitoring_runs r ON r.id = o.run_id
            WHERE f.case_domain_id IN ($placeholders) AND o.observed_at >= ? AND o.observed_at < ?
            ORDER BY o.observed_at, o.run_id", [...$ids, $from, $until]);
        while ($row = $rows->fetch()) {
            $byDetection[$row['detection_id']][] = $row;
        }
        return $byDetection;
    }

    private function auditSummary(array $cases, int $from, int $until, string $tld, bool $includeRuns): array
    {
        $findings = [];
        $sightingCount = $observationCount = 0;
        foreach ($cases as $case) {
            foreach ($case['domains'] as $domain) {
                $seen = self::inPeriod($case['discovered_at'], $from, $until);
                foreach ($domain['sightings'] as $sighting) {
                    $seen = $seen || $sighting['seen_in_period'];
                    $sightingCount += (int) $sighting['seen_in_period'];
                    $observationCount += count($sighting['observations']);
                }
                if ($seen) {
                    $key = $domain['domain'] . '/' . $case['category'];
                    $findings[$key] ??= ['domain' => $domain['domain'], 'category' => $case['category'], 'cases' => []];
                    $findings[$key]['cases'][] = $case['reference'];
                }
            }
        }
        $runs = $includeRuns ? $this->periodRuns($from, $until, $tld) : [];
        ksort($findings);
        return compact('findings', 'sightingCount', 'observationCount', 'runs');
    }

    private function periodRuns(int $from, int $until, string $tld): array
    {
        if ($tld === '') {
            return $this->rows('SELECT run_key, source_name, started_at, finished_at, status,
                domains_reviewed AS reviewed, domains_failed AS failed FROM monitoring_runs
                WHERE finished_at >= ? AND finished_at < ? ORDER BY finished_at, id', [$from, $until]);
        }
        return $this->rows('SELECT r.run_key, r.source_name, r.started_at, r.finished_at, r.status,
            COALESCE(c.reviewed, r.domains_reviewed) AS reviewed, COALESCE(c.failed, r.domains_failed) AS failed
            FROM monitoring_runs r LEFT JOIN monitoring_run_coverage c ON c.run_id = r.id AND c.tld = ?
            WHERE r.finished_at >= ? AND r.finished_at < ? AND (c.tld IS NOT NULL
                OR (r.scope_name = ? AND NOT EXISTS (SELECT 1 FROM monitoring_run_coverage x WHERE x.run_id = r.id)))
            ORDER BY r.finished_at, r.id', [$tld, $from, $until, $tld]);
    }

    private static function inPeriod(int|string $timestamp, int $from, int $until): bool
    {
        return (int) $timestamp >= $from && (int) $timestamp < $until;
    }

    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
