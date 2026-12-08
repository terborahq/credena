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

namespace App\Middleware;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

class CsrfViewMiddleware extends Middleware
{

    public function __invoke(Request $request, RequestHandler $handler)
    {
        $this->container->get('view')->getEnvironment()->addGlobal('csrf', [
            'field' => '
                <input type="hidden" name="'. $this->container->get('csrf')->getTokenNameKey() .'"
                 value="'. $this->container->get('csrf')->getTokenName() .'">
                <input type="hidden" name="'. $this->container->get('csrf')->getTokenValueKey() .'"
                 value="'. $this->container->get('csrf')->getTokenValue() .'">
            ',
        ]);
        $response = $handler->handle($request);
        return $response;
    }
}