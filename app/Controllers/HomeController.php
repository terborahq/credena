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

use App\Models\CaseStore;
use App\Models\Monitoring;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class HomeController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        $name = $this->container->get('auth')->user()['active'] ? 'home' : 'login';
        return $response->withHeader('Location', route($name))->withStatus(303);
    }

    public function dashboard(Request $request, Response $response): Response
    {
        if ($this->container->get('auth')->user()['admin'] && empty($_SESSION['monitoring_setup_prompted'])) {
            $settings = (new Monitoring(pdo()))->settings();
            if ($settings !== null && $settings['source'] === null) {
                $_SESSION['monitoring_setup_prompted'] = true;
                return $response->withHeader('Location', route('settings'))->withStatus(303);
            }
        }
        return view($response, 'dashboard.twig', $this->container->get(CaseStore::class)->dashboard((int) auth()->getUserId()));
    }
}
