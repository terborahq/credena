<?php

namespace App\Controllers;

use App\Lib\Input;
use App\Models\Catalog;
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
        $write(['Section','Metric / case','Value / domain','Category','Priority','Current status','Source','Discovered UTC','Current assessment']);
        foreach (['From (UTC)' => $start, 'Through (UTC)' => $end, 'TLD' => ($tld ?: 'All'), 'Cases discovered' => $report['cases'],
            'Unique domains attached' => $report['domains'], 'Actions recorded' => $report['actionCount'],
            'Monitoring runs' => $report['coverage']['runs'], 'Domain checks' => $report['coverage']['reviewed'] ?? 'No run data',
            'Failed checks' => $report['coverage']['failed'] ?? 'No run data'] as $label => $value) {
            $write(['Summary', $label, $value]);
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
        $rawTld = Input::text($query['tld'] ?? null, 'TLD', 63, false);
        $tld = '';
        if ($rawTld !== null) {
            $domain = idn_to_ascii(ltrim($rawTld, '.'), IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);
            if (!$domain || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $domain)) {
                throw new \InvalidArgumentException('Enter a valid TLD, such as example.');
            }
            $tld = strtolower($domain);
        }
        return compact('from', 'until', 'start', 'end', 'tld');
    }
}
