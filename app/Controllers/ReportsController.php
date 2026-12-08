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

use App\Lib\Input;
use App\Lib\ReportMetadata;
use App\Lib\ReportPdf;
use App\Models\Accounts;
use App\Models\Catalog;
use App\Models\Domains;
use App\Models\Reports;
use InvalidArgumentException;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ReportsController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        return $this->form($response);
    }

    public function download(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        $user = $this->container->get('auth')->user();
        $accounts = $this->assignees();
        try {
            $assignment = Input::text($input['assignee'] ?? '', 'Assignee', 30, false) ?? '';
            if (!$user['admin'] && !in_array($assignment, ['', 'me', 'unassigned'], true)) {
                return view($response->withStatus(403), 'error.twig', ['message' => 'Only administrators can select another assignee.']);
            }
            $owners = ['' => 'All visible cases', 'me' => 'Assigned to me', 'unassigned' => 'Unassigned'] + $accounts;
            $assignment = Input::choice($assignment, $owners, 'assignee');
            $assignee = match ($assignment) {
                '' => null,
                'me' => (int) $user['id'],
                'unassigned' => 0,
                default => (int) $assignment,
            };
            $mode = Input::choice($input['mode'] ?? null, ['period' => true, 'current' => true], 'report type');
            $from = $until = null;
            $status = '';
            $scope = 'Current queue (open and pending)';
            $filename = 'credena-current-cases';
            $metadata = ReportMetadata::fromAccount((new Accounts(pdo()))->account((int) $user['id']) ?? []);
            if ($mode === 'period') {
                $start = Input::text($input['from'] ?? null, 'Start date', 10);
                $end = Input::text($input['to'] ?? null, 'End date', 10);
                $from = Input::dateTime($start . 'T00:00', 'Start date');
                $until = Input::dateTime($end . 'T00:00', 'End date') + 86400;
                if ($until <= $from || $until - $from > 366 * 86400) {
                    throw new InvalidArgumentException('Choose a reporting period of 1–366 days.');
                }
                $status = Input::choice($input['status'] ?? '', ['' => 'All statuses'] + Catalog::STATUSES, 'status');
                $scope = "$start through $end (UTC)";
                $filename = "credena-$start-to-$end";
                $metadata['period_note'] = Input::text($input['period_note'] ?? null, 'Period note', 500, false);
            }
            $tld = Domains::tld($input['tld'] ?? null);
            $domainText = Input::text($input['domains'] ?? null, 'Domain names', 10000, false);
            $domains = $domainText === null ? [] : Domains::parse($domainText);
        } catch (InvalidArgumentException $error) {
            return $this->form($response->withStatus(422), $input, $error->getMessage(), $accounts);
        }

        $report = (new Reports(pdo()))->collect($from, $until, $tld, $domains, $status, $assignee);
        $filters = [$owners[$assignment]];
        if ($tld !== '') {
            $filters[] = 'TLD .' . $tld;
        }
        if ($status !== '') {
            $filters[] = Catalog::STATUSES[$status] . ' cases';
        }
        $pdf = (new ReportPdf())->render($report, $scope, $filters, $domains, $until, $metadata);

        return $response->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', "attachment; filename=\"$filename.pdf\"")
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Stream::create($pdf));
    }

    private function form(Response $response, array $input = [], ?string $error = null, ?array $accounts = null): Response
    {
        $defaults = [
            'from' => gmdate('Y-m-d', time() - 29 * 86400), 'to' => gmdate('Y-m-d'),
            'tld' => '', 'domains' => '', 'status' => '', 'assignee' => '', 'period_note' => '',
        ];
        $fields = array_intersect_key(array_filter($input, static fn($value) => is_string($value) && mb_check_encoding($value)), $defaults);
        return view($response, 'reports.twig', [
            'fields' => $fields + $defaults, 'error' => $error, 'assignees' => $accounts ?? $this->assignees(),
        ]);
    }

    private function assignees(): array
    {
        if (!$this->container->get('auth')->user()['admin']) {
            return [];
        }
        return array_column((new Accounts(pdo()))->all(), 'username', 'id');
    }
}
