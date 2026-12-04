<?php

namespace App\Models;

use PDO;

final class Statistics extends Store
{
    public function report(int $from, int $until, string $tld): array
    {
        $range = [$from, $until];
        $tldScope = ' AND EXISTS (SELECT 1 FROM case_domains d WHERE d.case_id = c.id AND d.tld = ?)';
        $scope = $tld === '' ? '' : $tldScope;
        $params = $tld === '' ? $range : [...$range, $tld];
        $categories = $this->rows('SELECT c.category AS label, COUNT(*) AS total FROM abuse_cases c
            WHERE c.discovered_at >= ? AND c.discovered_at < ?' . $scope . ' GROUP BY c.category ORDER BY total DESC, label', $params);
        $statuses = $this->rows('SELECT c.status AS label, COUNT(*) AS total FROM abuse_cases c
            WHERE c.discovered_at >= ? AND c.discovered_at < ?' . $scope . ' GROUP BY c.status ORDER BY label', $params);
        $origins = $this->rows('SELECT c.source AS label, COUNT(*) AS total FROM abuse_cases c
            WHERE c.discovered_at >= ? AND c.discovered_at < ?' . $scope . ' GROUP BY c.source ORDER BY label', $params);
        $caseWindow = 'c.discovered_at >= ? AND c.discovered_at < ?' . ($tld === '' ? '' : ' AND d.tld = ?');
        $domains = (int) $this->query("SELECT COUNT(DISTINCT d.domain) FROM case_domains d JOIN abuse_cases c ON c.id = d.case_id
            WHERE $caseWindow", $params)->fetchColumn();

        $actions = $this->rows("SELECT e.action_type AS label, e.outcome, COUNT(*) AS total
            FROM case_events e JOIN abuse_cases c ON c.id = e.case_id
            LEFT JOIN case_domains target ON target.id = e.domain_id
            WHERE e.event_type = 'action' AND e.occurred_at >= ? AND e.occurred_at < ?"
            . ($tld === '' ? '' : ' AND (target.tld = ? OR (e.domain_id IS NULL' . $tldScope . '))')
            . ' GROUP BY e.action_type, e.outcome ORDER BY total DESC, label, e.outcome', $tld === '' ? $range : [...$range, $tld, $tld]);

        $runScope = $tld === '' ? '' : ' AND scope_name = ?';
        $coverage = $this->monitoringCoverage($from, $until, $tld);
        $runCounts = $this->rows("SELECT status AS label, COUNT(*) AS total FROM monitoring_runs
            WHERE finished_at >= ? AND finished_at < ?" . $runScope . ' GROUP BY status ORDER BY label', $params);
        // Group days in UTC the same way across all supported databases.
        $pdoDriver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $day = $pdoDriver === 'mysql' ? 'c.discovered_at DIV 86400' : '(c.discovered_at / 86400)';
        $dailyRows = $this->rows("SELECT $day AS day, COUNT(*) AS total FROM abuse_cases c
            WHERE c.discovered_at >= ? AND c.discovered_at < ?" . $scope . ' GROUP BY 1 ORDER BY 1', $params);
        $daily = array_column($dailyRows, 'total', 'day');
        $trend = [];
        for ($date = $from; $date < $until; $date += 86400) {
            $trend[] = ['date' => gmdate('Y-m-d', $date), 'total' => (int) ($daily[intdiv($date, 86400)] ?? 0)];
        }

        return compact('categories', 'statuses', 'origins', 'domains', 'actions', 'coverage', 'runCounts', 'trend') + [
            'cases' => array_sum(array_column($categories, 'total')),
            'actionCount' => array_sum(array_column($actions, 'total')),
        ];
    }

    public function monitoringCoverage(int $from, int $until, string $tld): array
    {
        $runScope = $tld === '' ? '' : ' AND scope_name = ?';
        return $this->row("SELECT COUNT(*) AS runs, SUM(domains_reviewed) AS reviewed, SUM(domains_failed) AS failed
            FROM monitoring_runs WHERE finished_at >= ? AND finished_at < ? AND status IN ('completed','partial','failed')" . $runScope, $tld === '' ? [$from, $until] : [$from, $until, $tld]);
    }

    public function caseDomains(int $from, int $until, string $tld): iterable
    {
        $params = $tld === '' ? [$from, $until] : [$from, $until, $tld];
        $statement = $this->query('SELECT c.reference, d.domain, c.category, c.priority, c.status, c.source, c.discovered_at, d.disposition
            FROM case_domains d JOIN abuse_cases c ON c.id = d.case_id
            WHERE c.discovered_at >= ? AND c.discovered_at < ?' . ($tld === '' ? '' : ' AND d.tld = ?')
            . ' ORDER BY c.discovered_at, c.id, d.domain', $params);
        while ($row = $statement->fetch()) {
            yield $row;
        }
    }
}
