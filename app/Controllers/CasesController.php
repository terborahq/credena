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

use App\Lib\CaseAction;
use App\Lib\Input;
use App\Models\Accounts;
use App\Models\CaseStore;
use App\Models\Catalog;
use App\Models\Domains;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CasesController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        $options = ['status' => Catalog::STATUSES, 'category' => Catalog::CATEGORIES, 'priority' => Catalog::PRIORITIES,
            'source' => Catalog::SOURCES, 'assignee' => ['mine' => 'Assigned to me', 'unassigned' => 'Unassigned']];
        $query = $request->getQueryParams();
        $filters = [];
        foreach ($options as $key => $values) {
            $filters[$key] = is_string($query[$key] ?? null) && isset($values[$query[$key]]) ? $query[$key] : '';
        }
        $filters['q'] = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 253) : '';
        $data = $this->store()->queue($filters, (int) auth()->getUserId(), self::page($query['page'] ?? null));
        return view($response, 'cases/index.twig', $data + compact('options', 'filters'));
    }

    public function create(Request $request, Response $response): Response
    {
        $data = ['priority' => 'normal'];
        $error = null;
        if ($request->getMethod() === 'POST') {
            $data = (array) $request->getParsedBody();
            try {
                $reference = $this->store()->create($this->caseFields($data) + [
                    'discovered_at' => Input::dateTime($data['discovered_at'] ?? null, 'Discovery time', time()),
                ], Domains::parse($data['domains'] ?? null), (int) auth()->getUserId());
                flash('success', 'Case created.');
                return $this->back($response, $reference, 'overview');
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage();
                $response = $response->withStatus(422);
            }
        }
        return view($response, 'cases/create.twig', [
            'values' => array_filter($data, 'is_string'), 'formError' => $error,
            'users' => (new Accounts(pdo()))->activeAnalysts(),
        ]);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $case = $this->store()->find($args['reference']);
        if (!$case) {
            return $this->missing($response);
        }

        $id = (int) $case['id'];
        $query = $request->getQueryParams();
        $tabs = ['overview' => 'Overview', 'conversation' => 'Conversation', 'timeline' => 'Threat timeline'];
        $tab = is_string($query['tab'] ?? null) && isset($tabs[$query['tab']]) ? $query['tab'] : 'overview';
        $data = ['case' => $case, 'tabs' => $tabs, 'tab' => $tab, 'domains' => $this->store()->domains($id)];
        if ($tab === 'overview') {
            $data['users'] = (new Accounts(pdo()))->activeAnalysts();
            if ($case['intake_source'] === 'public') {
                $data['publicReport'] = $this->store()->publicReport($id);
            }
            $data['authorityReview'] = $this->store()->authorityReview($id);
            $data['authorityReceivedAt'] = $data['authorityReview']['received_at'] ?? $data['publicReport']['submitted_at'] ?? $case['discovered_at'];
            $data['submittedAt'] = $case['intake_source'] === 'monitoring' && $data['authorityReview'] === null
                ? null : $data['authorityReceivedAt'];
        } elseif ($tab === 'timeline') {
            $data['page'] = self::page($query['page'] ?? null);
            $events = $this->store()->timeline($id, $data['page']);
            $data['older'] = count($events) > 51;
            $data['events'] = array_slice($events, 0, 51);
            $data['referrals'] = $this->store()->registrarReferrals($id);
            $draft = $_SESSION['case_action_draft'] ?? null;
            $data['actionInput'] = [];
            if ($draft && $draft['reference'] === $case['reference']) {
                $data['actionInput'] = $draft['input'];
                unset($_SESSION['case_action_draft']);
            }
        } else {
            $data['shares'] = $this->store()->shares($id);
            $shares = array_column($data['shares'], null, 'id');
            $shareId = filter_var($query['thread'] ?? null, FILTER_VALIDATE_INT);
            $data['selected'] = $shares[$shareId] ?? null;
            $data['page'] = self::page($query['page'] ?? null);
            $data += $this->store()->messages($id, $data['selected'] ? (int) $data['selected']['id'] : null, $data['page']);
            $recent = $_SESSION['share_link'] ?? null;
            unset($_SESSION['share_link']);
            $data['newShare'] = $recent && $recent['case'] === $case['reference'] ? url('share', ['token' => $recent['token']]) : null;
        }
        return view($response, 'cases/show.twig', $data);
    }

    public function change(Request $request, Response $response, array $args): Response
    {
        $store = $this->store();
        $case = $store->find($args['reference']);
        if (!$case) {
            return $this->missing($response);
        }
        $id = (int) $case['id'];
        $actor = (int) auth()->getUserId();
        $data = (array) $request->getParsedBody();
        $tab = 'overview';
        $thread = null;
        try {
            switch ($args['operation']) {
                case 'settings':
                    $settings = $this->caseFields($data) + [
                        'status' => Input::choice($data['status'] ?? null, Catalog::STATUSES, 'status'),
                        'version' => Input::id($data['version'] ?? null, 'case version'),
                        'shared_summary' => Input::text($data['shared_summary'] ?? null, 'Shared summary', 5000, false),
                    ];
                    if (array_key_exists('authority_review', $data)) {
                        $track = Input::choice($data['authority_review'], [0 => 'Standard', 1 => 'Authority'], 'authority review setting') === '1';
                        $settings['authority_received_at'] = $track ? $this->authorityReceivedAt($case, $data) : null;
                    }
                    $store->updateCase($id, $actor, $settings);
                    $message = 'Case settings saved.';
                    break;
                case 'domains':
                    $store->addDomains($id, $actor, Domains::parse($data['domains'] ?? null));
                    $message = 'Domains added.';
                    break;
                case 'action':
                    $tab = 'timeline';
                    $store->recordAction($id, $actor, CaseAction::fromInput($data));
                    $message = 'Action recorded on the threat timeline.';
                    break;
                case 'message':
                    $tab = 'conversation';
                    $thread = Input::id($data['share_id'] ?? null, 'conversation', true);
                    $store->addMessage($id, $actor, Input::text($data['body'] ?? null, 'Message', 5000), $thread);
                    $message = $thread ? 'Reply posted.' : 'Internal note added.';
                    break;
                case 'share':
                    $tab = 'conversation';
                    $days = (int) Input::choice($data['days'] ?? null, [1 => 1, 7 => 7, 14 => 14, 30 => 30], 'expiry');
                    $token = $store->createShare($id, $actor, Input::text($data['label'] ?? null, 'Recipient label', 120), $days);
                    $_SESSION['share_link'] = ['case' => $case['reference'], 'token' => $token];
                    $message = 'Share link created.';
                    break;
                case 'revoke':
                    $tab = 'conversation';
                    $store->revokeShare($id, $actor, Input::id($data['share_id'] ?? null, 'share link'));
                    $message = 'Share link revoked.';
                    break;
                default:
                    return $this->missing($response);
            }
            flash('success', $message);
        } catch (InvalidArgumentException $exception) {
            flash('error', $exception->getMessage());
            if ($args['operation'] === 'action') {
                $fields = array_flip(['action_type', 'domain_id', 'detail', 'occurred_at', 'outcome', ...CaseAction::EXTRA_FIELDS]);
                $input = array_filter(array_intersect_key($data, $fields), static fn($value) => is_string($value) && mb_check_encoding($value));
                $_SESSION['case_action_draft'] = ['reference' => $case['reference'], 'input' => array_map(
                    static fn(string $value) => mb_substr($value, 0, 5000), $input)];
            }
        }
        return $this->back($response, $case['reference'], $tab, $thread);
    }

    private function caseFields(array $data): array
    {
        return [
            'category' => Input::choice($data['category'] ?? null, Catalog::CATEGORIES, 'category'),
            'priority' => Input::choice($data['priority'] ?? null, Catalog::PRIORITIES, 'priority'),
            'assigned_to' => Input::id($data['assigned_to'] ?? null, 'assignee', true),
            'note' => Input::text($data['note'] ?? null, 'Internal note', 5000, false) ?? '',
        ];
    }

    private function authorityReceivedAt(array $case, array $data): int
    {
        if ($case['intake_source'] === 'public') {
            return (int) $this->store()->publicReport((int) $case['id'])['submitted_at'];
        }
        $received = Input::dateTime($data['authority_received_at'] ?? null, 'Report received time', (int) $case['discovered_at']);
        if ($received > time()) {
            throw new InvalidArgumentException('Report received time cannot be in the future.');
        }
        return $received;
    }

    private function back(Response $response, string $reference, string $tab, ?int $thread = null): Response
    {
        $query = $thread ? compact('tab', 'thread') : compact('tab');
        return $response->withHeader('Location', route('case', compact('reference'), $query))->withStatus(303);
    }

    public static function page(mixed $value): int
    {
        return max(1, min(100000, filter_var($value, FILTER_VALIDATE_INT) ?: 1));
    }

    private function store(): CaseStore
    {
        return $this->container->get(CaseStore::class);
    }

    private function missing(Response $response): Response
    {
        return view($response->withStatus(404), 'error.twig', ['message' => 'Case or operation not found.']);
    }
}
