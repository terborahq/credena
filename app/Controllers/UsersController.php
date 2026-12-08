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
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// Foundry's administrator-managed user list, creation and profile controls.
final class UsersController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        return view($response, 'users/index.twig', ['users' => (new Accounts(pdo()))->all()]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->form($request, $response, null);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $account = (new Accounts(pdo()))->account((int) $args['id']);
        if (!$account) {
            return view($response->withStatus(404), 'error.twig', ['message' => 'User not found.']);
        }
        return $this->form($request, $response, $account);
    }

    private function form(Request $request, Response $response, ?array $user): Response
    {
        $values = $user ?? ['roles_mask' => Accounts::ANALYST, 'verified' => 1, 'status' => 0, 'panel_access' => 1];
        $error = null;
        if ($request->getMethod() === 'POST') {
            $data = (array) $request->getParsedBody();
            $values = array_replace($values, array_filter(
                array_intersect_key($data, array_flip(['email','username','roles_mask','verified','status','panel_access',
                    'registrar_iana_id','signature_name','signature_role','signature_contact'])),
                'is_string'
            ));
            try {
                $name = Accounts::username($data['username'] ?? null);
                $role = (int) Input::choice($data['roles_mask'] ?? null, [0 => 'Admin', 4 => 'Analyst'], 'role');
                $verified = (int) Input::choice($data['verified'] ?? null, [0 => 'Unverified', 1 => 'Verified'], 'verification state');
                $status = (int) Input::choice($data['status'] ?? null, [0 => 'Enabled', 5 => 'Suspended'], 'account status');
                $access = (int) Input::choice($data['panel_access'] ?? null, [0 => 'Pending', 1 => 'Approved'], 'approval state');
                $password = $data['password'] ?? '';
                if (!is_string($password) || $password !== ($data['password_confirmation'] ?? '')) {
                    throw new \InvalidArgumentException('The passwords must match.');
                }
                $accounts = new Accounts(pdo());
                $actor = (int) auth()->getUserId();
                $reportProfile = ReportMetadata::signatureInput($data);
                if (array_key_exists('registrar_iana_id', $data)) {
                    $reportProfile['registrar_iana_id'] = ReportMetadata::registrarIanaId($data['registrar_iana_id']);
                }
                if ($user) {
                    $changes = [
                        'email' => Input::email($data['email'] ?? $user['email']), 'username' => $name,
                        'role' => $role, 'verified' => $verified, 'status' => $status, 'access' => $access,
                    ];
                    $accounts->update((int) $user['id'], $actor, $changes, $password === '' ? null : $password,
                        ($data['clear_mfa'] ?? '') === 'yes', $reportProfile);
                } else {
                    $id = $accounts->create($data['email'] ?? null, $name, $password, $role, $verified, $status, $access, $reportProfile);
                    $accounts->audit($actor, 'user.create', 'user:' . $id);
                }
                flash('success', $user ? 'User updated.' : 'User created.');
                return $response->withHeader('Location', route('users'))->withStatus(303);
            } catch (\InvalidArgumentException $exception) {
                $error = $exception->getMessage();
                $response = $response->withStatus(422);
            }
        }
        return view($response, 'users/form.twig', ['user' => $values, 'editing' => $user !== null, 'formError' => $error]);
    }
}
