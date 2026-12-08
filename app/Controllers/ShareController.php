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
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ShareController extends Controller
{
    public function show(Request $request, Response $response, array $args): Response
    {
        $token = $args['token'];
        $store = $this->container->get(CaseStore::class);
        $case = $store->sharedCase($token);
        if (!$case) {
            return view($response->withStatus(404), 'cases/share-missing.twig');
        }
        $caseId = (int) $case['case_id'];
        $shareId = (int) $case['share_id'];
        $error = null;
        $values = [];
        if ($request->getMethod() === 'POST') {
            $data = (array) $request->getParsedBody();
            $values = array_filter(array_intersect_key($data, ['guest_name' => true, 'body' => true]), 'is_string');
            try {
                $store->guestReply($caseId, $token, Input::text($data['guest_name'] ?? null, 'Name', 120),
                    Input::text($data['body'] ?? null, 'Reply', 5000));
                return $response->withHeader('Location', route('share', ['token' => $token]))->withStatus(303);
            } catch (\InvalidArgumentException $exception) {
                $error = $exception->getMessage();
                $response = $response->withStatus(422);
            }
        }
        // Only projected case fields and this invite’s conversation are rendered.
        $domains = array_column($store->domains($caseId), 'domain');
        $page = CasesController::page($request->getQueryParams()['page'] ?? null);
        return view($response, 'cases/share.twig', compact('case', 'token', 'domains', 'error', 'values', 'page')
            + $store->messages($caseId, $shareId, $page));
    }
}
