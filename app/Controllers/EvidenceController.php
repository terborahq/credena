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
use App\Models\CaseStore;
use App\Models\Catalog;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class EvidenceController extends Controller
{
    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->evidence($request, $response, $args, null);
    }

    public function change(Request $request, Response $response, array $args): Response
    {
        return $this->evidence($request, $response, $args, $args['operation']);
    }

    private function evidence(Request $request, Response $response, array $args, ?string $operation): Response
    {
        $store = $this->container->get(CaseStore::class);
        $case = $store->find($args['reference']);
        $domainId = (int) $args['domain'];
        $evidence = $case ? $store->evidence((int) $case['id'], $domainId) : null;
        if (!$evidence) {
            return view($response->withStatus(404), 'error.twig', ['message' => 'Domain evidence not found.']);
        }
        $data = (array) $request->getParsedBody();
        $message = null;
        if ($operation !== null) {
            $id = (int) $case['id'];
            $actor = (int) auth()->getUserId();
            try {
                switch ($operation) {
                    case 'snapshot':
                        $store->snapshot($id, $domainId, $actor, $this->snapshotFields($data));
                        $success = 'Evidence snapshot saved.';
                        break;
                    case 'sighting':
                        $store->detection($id, $domainId, $actor, $this->detectionFields($data));
                        $success = 'Source sighting saved.';
                        break;
                    case 'sighting-update':
                        $last = Input::dateTime($data['last_seen_at'] ?? null, 'Last seen');
                        if ($last === null) {
                            throw new InvalidArgumentException('Enter the last seen time.');
                        }
                        $store->updateDetection($id, $domainId, Input::id($data['detection_id'] ?? null, 'sighting'), $actor,
                            $last, Input::dateTime($data['cleared_at'] ?? null, 'Delisted'));
                        $success = 'Source sighting updated.';
                        break;
                    case 'assessment':
                        $store->setDisposition($id, $domainId, $actor,
                            Input::choice($data['disposition'] ?? null, Catalog::DISPOSITIONS, 'assessment'));
                        $success = 'Domain assessment saved.';
                        break;
                    default:
                        return view($response->withStatus(404), 'error.twig', ['message' => 'Evidence operation not found.']);
                }
                flash('success', $success);
                return $response->withHeader('Location', route('domain', ['reference' => $case['reference'], 'domain' => $domainId]))->withStatus(303);
            } catch (InvalidArgumentException $error) {
                $message = $error->getMessage();
                $response = $response->withStatus(422);
            }
        }
        return view($response, 'cases/domain.twig', $evidence + ['case' => $case, 'formError' => $message,
            'values' => array_filter($data, 'is_string'), 'operation' => $operation]);
    }

    private function snapshotFields(array $data): array
    {
        $fields = [
            'registrar' => Input::text($data['registrar'] ?? null, 'Registrar', 255, false),
            'contact_email' => Input::text($data['contact_email'] ?? null, 'Contact email', 249, false),
            'hosting_provider' => Input::text($data['hosting_provider'] ?? null, 'Hosting provider', 255, false),
            'dns_records' => Input::jsonList($data['dns_records'] ?? null, 'DNS records'),
            'ip_details' => Input::jsonList($data['ip_details'] ?? null, 'IP details'),
            'domain_statuses' => Input::jsonList($data['domain_statuses'] ?? null, 'Domain statuses'),
            'registration_dates' => Input::jsonList($data['registration_dates'] ?? null, 'Registration dates'),
            'registration_source' => ($data['registration_source'] ?? '') === '' ? null :
                Input::choice($data['registration_source'], Catalog::REGISTRATION_SOURCES, 'registration source'),
        ];
        if ($fields['contact_email'] !== null) {
            $fields['contact_email'] = Input::email($fields['contact_email']);
        }
        if (!array_filter($fields)) {
            throw new InvalidArgumentException('Enter at least one piece of evidence.');
        }
        return $fields + ['captured_at' => Input::dateTime($data['captured_at'] ?? null, 'Capture time', time())];
    }

    private function detectionFields(array $data): array
    {
        $first = Input::dateTime($data['first_seen_at'] ?? null, 'First seen', time());
        $last = Input::dateTime($data['last_seen_at'] ?? null, 'Last seen', $first);
        $cleared = Input::dateTime($data['cleared_at'] ?? null, 'Delisted');
        if ($last < $first || ($cleared !== null && $cleared < $last)) {
            throw new InvalidArgumentException('Last seen must be on or after first seen. Delisting must be on or after last seen.');
        }
        return [
            'source_name' => Input::text($data['source_name'] ?? null, 'Source', 190),
            'source_reference' => Input::text($data['source_reference'] ?? null, 'Source reference', 255, false),
            'first_seen_at' => $first, 'last_seen_at' => $last, 'cleared_at' => $cleared,
            'note' => Input::text($data['note'] ?? null, 'Sighting note', 5000, false),
        ];
    }
}
