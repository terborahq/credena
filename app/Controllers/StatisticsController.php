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

namespace App\Controllers;

use App\Lib\AuditCsv;
use App\Lib\Input;
use App\Lib\ReportMetadata;
use App\Models\Accounts;
use App\Models\Catalog;
use App\Models\Domains;
use App\Models\Statistics;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class StatisticsController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        try {
            $filter = $this->filter($request->getQueryParams());
        } catch (\InvalidArgumentException $error) {
            flash('error', $error->getMessage());
            return $response->withHeader('Location', route('statistics'))->withStatus(303);
        }
        return view($response, 'statistics.twig', $filter + (new Statistics(pdo()))->report($filter['from'], $filter['until'], $filter['tld']));
    }

    public function export(Request $request, Response $response): Response
    {
        try {
            ['from' => $from, 'until' => $until, 'tld' => $tld, 'start' => $start, 'end' => $end] = $this->filter($request->getQueryParams());
        } catch (\InvalidArgumentException $error) {
            return view($response->withStatus(422), 'error.twig', ['message' => $error->getMessage()]);
        }
        $store = new Statistics(pdo());
        $report = $store->report($from, $until, $tld);
        $stream = fopen('php://temp', 'w+b');
        $write = static fn(array $data) => fputcsv($stream, array_pad($data, 9, ''), ',', '"', '');
        $coverage = $report['coverage'];
        $write(['Section','Metric / case','Value / domain','Category','Priority','Current status','Source','Discovered UTC','Current assessment']);
        foreach (['From (UTC)' => $start, 'Through (UTC)' => $end, 'TLD' => ($tld ?: 'All'), 'Cases discovered' => $report['cases'],
            'Unique domains attached' => $report['domains'], 'Actions recorded' => $report['actionCount'],
            'Monitoring runs' => $coverage['runs'], 'Legacy runs with aggregate counts only' => $coverage['legacy_runs'],
            'Unique inventory names' => $coverage['inventory'] ?? 'No domain-level run data',
            'Unique domains checked' => $coverage['unique_checked'] ?? 'No domain-level run data',
            'Successful checks' => $coverage['reviewed'] ?? 'No run data', 'Failed checks' => $coverage['failed'] ?? 'No run data',
            'Skipped checks' => $coverage['skipped'] ?? 'No domain-level run data'] as $label => $value) {
            $write(['Summary', $label, $value]);
        }
        $author = (new Accounts(pdo()))->account((int) auth()->getUserId()) ?? [];
        foreach (ReportMetadata::fromAccount($author) as $field => $value) {
            $write(['Summary', ReportMetadata::LABELS[$field], AuditCsv::safeCell($value)]);
        }
        if ($coverage['by_tld']) {
            $write(['TLD coverage', 'TLD', 'Inventory names', 'Unique checked', 'Check attempts', 'Failed', 'Skipped', 'Unchecked names', 'Elapsed UTC days without checks']);
            foreach ($coverage['by_tld'] as $suffix => $row) {
                $write(['TLD coverage', '.' . $suffix, $row['inventory'], $row['unique_checked'], $row['reviewed'] + $row['failed'],
                    $row['failed'], $row['skipped'], $row['unreviewed'], $row['days_without_checks']]);
            }
        }
        foreach ($coverage['feeds'] as $feed => $counts) {
            $write(['Feed coverage', $feed, 'Successful', $counts['reviewed'], 'Failed', $counts['failed'], 'Skipped', $counts['skipped']]);
        }
        foreach ($coverage['methodology'] as $category => $method) {
            $write(['Methodology', $category, $method]);
        }
        foreach (['categories' => Catalog::CATEGORIES, 'statuses' => Catalog::STATUSES, 'origins' => Catalog::SOURCES, 'runCounts' => []] as $section => $labels) {
            foreach ($report[$section] as $row) {
                $write([$section, $labels[$row['label']] ?? ucfirst($row['label']), $row['total']]);
            }
        }
        foreach ($report['actions'] as $row) {
            $write(['Actions', (Catalog::ACTIONS[$row['label']] ?? $row['label']) . ' / ' . Catalog::OUTCOMES[$row['outcome']], $row['total']]);
        }
        foreach ($report['trend'] as $row) {
            $write(['Daily discoveries', $row['date'], $row['total']]);
        }
        foreach ($store->caseDomains($from, $until, $tld) as $row) {
            $write(['Case domain', $row['reference'], $row['domain'], Catalog::CATEGORIES[$row['category']], Catalog::PRIORITIES[$row['priority']],
                Catalog::STATUSES[$row['status']], Catalog::SOURCES[$row['source']], gmdate('Y-m-d H:i:s', $row['discovered_at']),
                Catalog::DISPOSITIONS[$row['disposition']]]);
        }
        rewind($stream);
        return $response->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename=\"credena-$start-to-$end.csv\"")
            ->withBody(Stream::create($stream));
    }

    private function filter(array $query): array
    {
        $start = is_string($query['from'] ?? null) ? $query['from'] : gmdate('Y-m-d', time() - 29 * 86400);
        $end = is_string($query['to'] ?? null) ? $query['to'] : gmdate('Y-m-d');
        $from = Input::dateTime($start . 'T00:00', 'Start date');
        $until = Input::dateTime($end . 'T00:00', 'End date') + 86400;
        if ($until <= $from || $until - $from > 366 * 86400) {
            throw new \InvalidArgumentException('Choose a reporting period of 1–366 days.');
        }
        $tld = Domains::tld($query['tld'] ?? null);
        return compact('from', 'until', 'start', 'end', 'tld');
    }
}
