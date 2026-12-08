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
use App\Models\Accounts;
use App\Models\ReportArchive;
use InvalidArgumentException;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ReportArchiveController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        $page = filter_var($request->getQueryParams()['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        return $this->listing($response, $page);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $issue = (new ReportArchive(pdo()))->find($args['id']);
        return $issue === null ? $this->missing($response) : $this->detail($response, $issue);
    }

    public function issue(Request $request, Response $response): Response
    {
        $input = (array) $request->getParsedBody();
        try {
            [$from, $until] = ReportArchive::period($input['from'] ?? null, $input['through'] ?? null);
            $tld = Input::text($input['tld'] ?? null, 'TLD', 64);
            [$issuer, $metadata] = $this->author();
            $metadata['period_note'] = Input::text($input['period_note'] ?? null, 'Period note', 500, false);
            $issue = (new ReportArchive(pdo()))->issue($tld, $from, $until, $issuer, metadata: $metadata);
        } catch (InvalidArgumentException $error) {
            return $this->listing($response->withStatus(422), 1, $error->getMessage(), $input);
        }
        return $this->redirect($response, $issue['id']);
    }

    public function correct(Request $request, Response $response, array $args): Response
    {
        $store = new ReportArchive(pdo());
        $previous = $store->find($args['id']);
        if ($previous === null) {
            return $this->missing($response);
        }
        $input = (array) $request->getParsedBody();
        try {
            $reason = Input::text($input['reason'] ?? null, 'Correction reason', 500);
            [$issuer, $metadata] = $this->author();
            $metadata['period_note'] = Input::text($input['period_note'] ?? $previous['period_note'], 'Period note', 500, false);
            $issue = $store->issue($previous['tld'] === '' ? null : $previous['tld'], (int) $previous['period_from'], (int) $previous['period_until'],
                $issuer, $previous['id'], $reason, $metadata);
        } catch (InvalidArgumentException $error) {
            return $this->detail($response->withStatus(422), $previous, $error->getMessage(), $input);
        }
        return $this->redirect($response, $issue['id']);
    }

    public function download(Request $request, Response $response, array $args): Response
    {
        $store = new ReportArchive(pdo());
        $issue = $store->find($args['id']);
        if ($issue === null) {
            return $this->missing($response);
        }
        $format = $args['format'];
        $start = gmdate('Y-m-d', (int) $issue['period_from']);
        $end = gmdate('Y-m-d', (int) $issue['period_until'] - 1);
        $filename = 'credena-' . ($issue['tld'] === '' ? 'workspace' : $issue['tld']) . "-$start-$end-v" . $issue['version'] . '.' . $format;
        return $response->withHeader('Content-Type', $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', "attachment; filename=\"$filename\"")
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(Stream::create($store->artifact($issue, $format)));
    }

    private function listing(Response $response, int $page, ?string $error = null, array $input = []): Response
    {
        return view($response, 'report-archive.twig', (new ReportArchive(pdo()))->page($page) + [
            'error' => $error,
        ] + self::draft($input, ['tld' => '', 'period_note' => '', 'from' => gmdate('Y-m-d', strtotime('first day of last month')),
            'through' => gmdate('Y-m-d', strtotime('last day of last month'))]));
    }

    private function detail(Response $response, array $issue, ?string $error = null, array $input = []): Response
    {
        return view($response, 'report-archive.twig', [
            'issue' => $issue, 'successor' => (new ReportArchive(pdo()))->successor($issue['id']), 'error' => $error,
        ] + self::draft($input, ['period_note' => $issue['period_note'], 'reason' => '']));
    }

    private static function draft(array $input, array $defaults): array
    {
        return array_filter(array_intersect_key($input, $defaults), static fn($value) => is_string($value) && mb_check_encoding($value)) + $defaults;
    }

    private function author(): array
    {
        $user = $this->container->get('auth')->user();
        return [$user['username'] . ' (#' . $user['id'] . ')',
            ReportMetadata::fromAccount((new Accounts(pdo()))->account((int) $user['id']) ?? [])];
    }

    private function missing(Response $response): Response
    {
        return view($response->withStatus(404), 'error.twig', ['message' => 'Archived report not found.']);
    }

    private function redirect(Response $response, string $id): Response
    {
        return $response->withHeader('Location', route('reports.archive.show', ['id' => $id]))->withStatus(303);
    }
}
