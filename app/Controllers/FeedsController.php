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

use App\Models\Monitoring;
use App\Monitoring\FeedRegistry;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class FeedsController extends Controller
{
    public function index(Request $request, Response $response): Response
    {
        $monitoring = new Monitoring(pdo());
        $feeds = [];
        foreach (FeedRegistry::discover() as $key => $feed) {
            $name = $feed->name();
            $feeds[] = [
                'key' => $key, 'name' => $name, 'reference' => $feed->reference(),
                'ready' => $feed->ready(), 'configuration' => $feed->configuration(), 'run' => $monitoring->latestRun($key),
            ];
        }
        return view($response, 'feeds.twig', ['feeds' => $feeds]);
    }
}
