<?php

namespace App\Models;

final class Reports extends Store
{
    public function collect(?int $from, ?int $until, string $tld, array $domains, string $status, ?int $assignee): array
    {
        $filters = [];
        $params = [];
        if ($from === null) {
            $filters[] = "c.status IN ('open','pending')";
        } else {
            $filters[] = "(c.discovered_at >= ? AND c.discovered_at < ?
                OR EXISTS (SELECT 1 FROM case_events e WHERE e.case_id = c.id AND e.event_type = 'action'
                    AND (e.domain_id IS NULL OR e.domain_id = d.id) AND e.occurred_at >= ? AND e.occurred_at < ?)
                OR EXISTS (SELECT 1 FROM domain_detections f WHERE f.case_domain_id = d.id
                    AND f.first_seen_at < ? AND (f.last_seen_at >= ? OR f.cleared_at >= ?)))";
            $params = [$from, $until, $from, $until, $until, $from, $from];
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

        $rows = $this->rows('SELECT c.id, c.reference, c.category, c.priority, c.status, c.source,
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
            $sightings = $this->rows("SELECT d.case_domain_id, d.source_name, d.source_reference, d.first_seen_at, d.last_seen_at, d.cleared_at, e.observed_url
                FROM domain_detections d LEFT JOIN monitoring_evidence e ON e.detection_id = d.id WHERE d.case_domain_id IN ($in)"
                . ($from === null ? '' : ' AND first_seen_at < ? AND (last_seen_at >= ? OR cleared_at >= ?)')
                . ' ORDER BY d.first_seen_at, d.id', $from === null ? $ids : [...$ids, $until, $from, $from]);
            foreach ($sightings as $row) {
                $domainId = $row['case_domain_id'];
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
            $actions = $this->rows("SELECT case_id, domain_id, action_type, outcome, detail, occurred_at
                FROM case_events WHERE event_type = 'action' AND case_id IN (" . self::placeholders($ids) . ')'
                . ($from === null ? '' : ' AND occurred_at >= ? AND occurred_at < ?')
                . ' ORDER BY occurred_at, id', $from === null ? $ids : [...$ids, $from, $until]);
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
        return compact('cases', 'statuses', 'categories', 'months', 'coverage', 'actionsByType', 'actionOutcomes') + [
            'actionCount' => array_sum($actionsByType), 'domainCount' => count($domainNames),
        ];
    }

    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
