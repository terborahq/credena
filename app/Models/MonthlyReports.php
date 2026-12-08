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
use App\Lib\Mail;
use App\Lib\ReportMetadata;
use App\Lib\ReportPdf;
use PDO;

final class MonthlyReports extends Store
{
    private const ISSUER = 'Credena monthly job';

    public function run(int $from, int $until): array
    {
        $archive = new ReportArchive($this->pdo);
        $reports = new Reports($this->pdo);
        $tlds = $this->reportingTlds($reports, $from, $until);
        $workspace = $archive->issue(null, $from, $until, self::ISSUER);
        foreach ($tlds as $tld) {
            $archive->issue($tld, $from, $until, self::ISSUER);
        }
        $result = ['archived' => count($tlds) + 1, 'sent' => 0, 'failed' => 0, 'emailEnabled' => envi('MAIL_DRIVER') === 'smtp'];
        if (!$result['emailEnabled']) {
            return $result;
        }

        $delivered = [];
        $firstWorkspaceDelivery = null;
        $deliveries = $this->rows('SELECT user_id, scope, archive_id FROM monthly_report_deliveries
            WHERE period_from = ? ORDER BY sent_at, user_id', [$from]);
        foreach ($deliveries as $delivery) {
            $delivered[$delivery['user_id']][$delivery['scope']] = true;
            $firstWorkspaceDelivery ??= $delivery['archive_id'];
        }
        if ($firstWorkspaceDelivery !== null) {
            $workspace = $archive->find($firstWorkspaceDelivery) ?? $workspace;
        }

        $accounts = new Accounts($this->pdo);
        $period = Reports::periodLabel($from, $until);
        $month = gmdate('Y-m', $from);
        $workspaceFiles = null;
        foreach ($accounts->all() as $account) {
            $id = (int) $account['id'];
            if (!Accounts::active($account)) {
                continue;
            }
            if ((int) $account['roles_mask'] === Accounts::ADMIN && !isset($delivered[$id]['workspace'])) {
                $workspaceFiles ??= $this->workspaceFiles($archive, $workspace, $month);
                $this->deliver($accounts, $id, 'workspace', $from, $month, $period, $workspaceFiles, $workspace['id'], $result);
            }
            if (!isset($delivered[$id]['assigned'])) {
                $report = $reports->auditPeriod($from, $until, assignee: $id);
                $label = 'Cases assigned to ' . $account['username'];
                $issue = ['period_from' => $from, 'period_until' => $until, 'scope' => $label,
                    'issued_at' => time(), 'issuer' => self::ISSUER] + ReportMetadata::fromAccount($account);
                $pdf = (new ReportPdf())->render($report, $period, [$label], [], $until, $issue);
                $csv = AuditCsv::render($report, $issue);
                $files = self::files("credena-assigned-$month", $pdf, $csv);
                $this->deliver($accounts, $id, 'assigned', $from, $month, $period, $files, null, $result);
            }
        }
        return $result;
    }

    private function reportingTlds(Reports $reports, int $from, int $until): array
    {
        $monitoring = new Monitoring($this->pdo);
        $settings = $monitoring->settings();
        $configured = explode(', ', $settings['registry_tlds'] ?? '');
        if (($settings['source'] ?? null) === 'registry_axfr') {
            foreach (explode(', ', $settings['axfr_zones']) as $zone) {
                $configured[] = str_contains($zone, '.') ? substr($zone, strrpos($zone, '.') + 1) : $zone;
            }
        }
        $runTlds = $this->query("SELECT c.tld FROM monitoring_run_coverage c JOIN monitoring_runs r ON r.id = c.run_id
            WHERE r.finished_at >= ? AND r.finished_at < ?
            UNION SELECT scope_name FROM monitoring_runs WHERE finished_at >= ? AND finished_at < ?
                AND scope_name <> 'workspace'", [$from, $until, $from, $until])->fetchAll(PDO::FETCH_COLUMN);
        $tlds = array_fill_keys([...$configured, ...$runTlds, ...$reports->periodCaseTlds($from, $until)], true);
        foreach ($monitoring->inventoryNames() as $domain) {
            $tlds[substr($domain, strrpos($domain, '.') + 1)] = true;
        }
        unset($tlds['']);
        ksort($tlds, SORT_STRING);
        return array_map('strval', array_keys($tlds));
    }

    private function workspaceFiles(ReportArchive $archive, array $issue, string $month): array
    {
        $files = [];
        foreach (['pdf', 'csv'] as $format) {
            $stream = $archive->artifact($issue, $format);
            try {
                $files[$format] = stream_get_contents($stream);
            } finally {
                fclose($stream);
            }
        }
        return self::files("credena-workspace-$month-v" . $issue['version'], $files['pdf'], $files['csv']);
    }

    private static function files(string $filename, string $pdf, string $csv): array
    {
        return ["$filename.pdf" => [$pdf, 'application/pdf'], "$filename.csv" => [$csv, 'text/csv']];
    }

    private function deliver(Accounts $accounts, int $id, string $scope, int $from, string $month, string $period,
        array $files, ?string $archiveId, array &$result): void
    {
        $workspace = $scope === 'workspace';
        // Check current eligibility and use the current account address at send time.
        $account = $accounts->account($id);
        if (!$account || !Accounts::active($account) || ($workspace && (int) $account['roles_mask'] !== Accounts::ADMIN)) {
            return;
        }
        $title = $workspace ? 'workspace' : 'assigned cases';
        $subject = "Credena monthly report · $title · $month";
        $body = "<p>Your Credena $title report for $period is attached as PDF and CSV.</p>";
        $fromAddress = ['email' => envi('MAIL_FROM_ADDRESS'), 'name' => envi('MAIL_FROM_NAME', 'Credena')];
        if (!Mail::send($subject, $body, $fromAddress, ['email' => $account['email'], 'name' => $account['username'] ?? ''], $files)) {
            $result['failed']++;
            error_log("Credena monthly report delivery failed for user #$id ($scope).");
            return;
        }
        $this->query('INSERT INTO monthly_report_deliveries (period_from, user_id, scope, sent_at, archive_id) VALUES (?, ?, ?, ?, ?)',
            [$from, $id, $scope, time(), $archiveId]);
        $result['sent']++;
    }
}
