<?php

namespace App\Models;

use App\Monitoring\RunCoverage;
use PDO;

final class Coverage extends Store
{
    public const METHODS = [
        'Phishing' => 'Spamhaus DBL phishing codes, OpenPhish, PhishTank, and NetAPI phishing signals.',
        'Malware' => 'SURBL MW, Spamhaus DBL malware codes, URLhaus, and NetAPI malware sinkhole signals.',
        'Botnets' => 'Spamhaus DBL botnet codes.',
        'Pharming' => 'Operator review or a dedicated source. Compare DNS and delegation evidence with a known-good baseline and record corroborated redirect or resolution abuse.',
        'Spam as a delivery vector' => 'Operator review or a dedicated source. Preserve message or mail-gateway evidence linking the spam to phishing, malware, botnets, or pharming.',
    ];

    public function inventory(int $revision): ?RunCoverage
    {
        $saved = $this->rows('SELECT tld, domains FROM monitoring_inventory_snapshots WHERE revision = ?', [$revision]);
        $inventories = [];
        foreach ($saved as $row) {
            $inventories[$row['tld']] = self::decodeDomains($row['domains']);
        }
        if (!$inventories) {
            // A single query reads the inventory and its revision together, even during an import.
            $statement = $this->query('SELECT d.domain FROM monitored_domains d
                JOIN monitoring_settings s ON s.id = 1 AND s.source = d.source
                WHERE s.revision = ? ORDER BY d.domain', [$revision]);
            while (($domain = $statement->fetchColumn()) !== false) {
                $inventories[substr($domain, strrpos($domain, '.') + 1)][] = $domain;
            }
            if (!$inventories) {
                return null;
            }
            $this->transaction(function () use ($revision, $inventories) {
                $conflict = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? ' ON DUPLICATE KEY UPDATE revision = monitoring_inventory_snapshots.revision'
                    : ' ON CONFLICT (revision, tld) DO NOTHING';
                foreach ($inventories as $tld => $domains) {
                    $this->query('INSERT INTO monitoring_inventory_snapshots (revision, tld, domains) VALUES (?, ?, ?)' . $conflict,
                        [$revision, $tld, base64_encode(gzencode(json_encode($domains, JSON_THROW_ON_ERROR)))]);
                }
            });
        }
        return new RunCoverage($revision, $inventories);
    }

    public function saveRun(int $runId, RunCoverage $coverage): void
    {
        foreach ($coverage->rows() as $row) {
            $this->query('INSERT INTO monitoring_run_coverage
                (run_id, tld, revision, inventory_size, reviewed, failed, partial_checks) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$runId, ...array_values($row)]);
        }
    }

    public function report(int $from, int $until, string $tld): array
    {
        $window = "r.finished_at >= ? AND r.finished_at < ? AND r.status IN ('completed','partial','failed')";
        $legacy = $this->rows("SELECT r.status, COUNT(*) AS runs, SUM(r.domains_reviewed) AS reviewed, SUM(r.domains_failed) AS failed
            FROM monitoring_runs r WHERE $window
            AND NOT EXISTS (SELECT 1 FROM monitoring_run_coverage c WHERE c.run_id = r.id)"
            . ($tld === '' ? '' : ' AND r.scope_name = ?') . ' GROUP BY r.status', $tld === '' ? [$from, $until] : [$from, $until, $tld]);
        $statement = $this->query("SELECT c.*, r.source_name, r.status, r.finished_at
            FROM monitoring_run_coverage c JOIN monitoring_runs r ON r.id = c.run_id WHERE $window"
            . ($tld === '' ? '' : ' AND c.tld = ?'), $tld === '' ? [$from, $until] : [$from, $until, $tld]);

        $byTld = $feeds = $runStates = $groups = $days = [];
        $completeFrom = intdiv($from + 86399, 86400) * 86400;
        $completeUntil = min($until, intdiv(time(), 86400) * 86400);
        $completeDays = max(0, intdiv($completeUntil - $completeFrom, 86400));
        while ($row = $statement->fetch()) {
            $name = $row['tld'];
            $seen = (int) $row['reviewed'];
            $size = (int) $row['inventory_size'];
            $failed = (int) $row['failed'];
            $byTld[$name] ??= ['reviewed' => 0, 'failed' => 0, 'skipped' => 0];
            $byTld[$name]['reviewed'] += $seen;
            $byTld[$name]['failed'] += $failed;
            $byTld[$name]['skipped'] += $size - $seen - $failed;
            $runStates[$row['run_id']] = $row['status'];
            if ($seen && $row['finished_at'] >= $completeFrom && $row['finished_at'] < $completeUntil) {
                $days[$name][intdiv((int) $row['finished_at'], 86400)] = true;
            }

            $feed = $row['source_name'];
            $feeds[$feed] ??= ['reviewed' => 0, 'failed' => 0, 'skipped' => 0];
            $feeds[$feed]['reviewed'] += $seen;
            $feeds[$feed]['failed'] += $failed;
            $feeds[$feed]['skipped'] += $size - $seen - $failed;

            $group = &$groups[$name][$row['revision']];
            $group ??= ['all' => false, 'bits' => null];
            if ($seen === $size) {
                $group = ['all' => true, 'bits' => null];
            } elseif ($seen && !$group['all']) {
                $bits = gzdecode(base64_decode($row['partial_checks'], true));
                $group['bits'] = $group['bits'] === null ? $bits : ($group['bits'] | $bits);
            }
            unset($group);
        }

        foreach ($groups as $name => $revisions) {
            $unique = [];
            foreach ($revisions as $revision => ['all' => $all, 'bits' => $bits]) {
                $encoded = $this->query('SELECT domains FROM monitoring_inventory_snapshots WHERE revision = ? AND tld = ?',
                    [$revision, $name])->fetchColumn();
                foreach (self::decodeDomains($encoded) as $position => $domain) {
                    $unique[$domain] = ($unique[$domain] ?? false) || $all
                        || ($bits !== null && (ord($bits[intdiv($position, 8)]) & (1 << ($position % 8))) !== 0);
                }
            }
            $byTld[$name]['inventory'] = count($unique);
            $byTld[$name]['unique_checked'] = count(array_filter($unique));
            $byTld[$name]['unreviewed'] = $byTld[$name]['inventory'] - $byTld[$name]['unique_checked'];
            $byTld[$name]['days_without_checks'] = $completeDays - count($days[$name] ?? []);
        }
        ksort($byTld);
        ksort($feeds);
        $legacyRuns = array_sum(array_column($legacy, 'runs'));
        $runs = count($runStates) + $legacyRuns;
        $statuses = array_count_values($runStates);
        foreach ($legacy as $row) {
            $statuses[$row['status']] = ($statuses[$row['status']] ?? 0) + (int) $row['runs'];
        }
        ksort($statuses);
        $runCounts = [];
        foreach ($statuses as $label => $total) {
            $runCounts[] = compact('label', 'total');
        }
        return [
            'runs' => $runs,
            'reviewed' => $runs ? array_sum(array_column($legacy, 'reviewed')) + array_sum(array_column($byTld, 'reviewed')) : null,
            'failed' => $runs ? array_sum(array_column($legacy, 'failed')) + array_sum(array_column($byTld, 'failed')) : null,
            'skipped' => $byTld ? array_sum(array_column($byTld, 'skipped')) : null,
            'inventory' => $byTld ? array_sum(array_column($byTld, 'inventory')) : null,
            'unique_checked' => $byTld ? array_sum(array_column($byTld, 'unique_checked')) : null,
            'legacy_runs' => $legacyRuns,
            'by_tld' => $byTld,
            'feeds' => $feeds,
            'run_counts' => $runCounts,
            'methodology' => self::METHODS,
        ];
    }

    private static function decodeDomains(string $encoded): array
    {
        return json_decode(gzdecode(base64_decode($encoded, true)), true, flags: JSON_THROW_ON_ERROR);
    }
}
