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

function envi(string $name, mixed $default = null): mixed
{
    return $_ENV[$name] ?? $default;
}

function pdo(): PDO
{
    global $container;
    return $container->get('pdo');
}

function auth(): \Pinga\Auth\Auth
{
    global $container;
    return $container->get('pinga');
}

function route(string $name, array $arguments = [], array $query = []): string
{
    global $container;
    return $container->get('router')->urlFor($name, $arguments, $query);
}

function url(string $name, array $arguments = [], array $query = []): string
{
    return rtrim(envi('APP_URL', 'http://localhost:8080'), '/') . route($name, $arguments, $query);
}

function view($response, string $page, array $data = [])
{
    global $container;
    return $container->get('view')->render($response, $page, $data);
}

function flash(string $type, string $message): void
{
    global $container;
    $container->get('flash')->addMessage($type, $message);
}


function get_client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function get_client_location(): ?string
{
    return null;
}

function checkPasswordComplexity(string $password): bool
{
    return strlen($password) >= 12 && strlen($password) <= 255
        && (new \ZxcvbnPhp\Zxcvbn())->passwordStrength($password)['score'] >= 3;
}

function validateWebAuthnClientData(string $encodedClientData): string
{
    $decoded = base64_decode($encodedClientData, true);
    $data = $decoded === false ? null : json_decode($decoded, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !is_string($data['origin'] ?? null)
        || !hash_equals(rtrim(envi('APP_URL'), '/'), $data['origin'])
        || ($data['crossOrigin'] ?? false) !== false || isset($data['topOrigin'])) {
        throw new InvalidArgumentException('Invalid WebAuthn origin.');
    }
    return $decoded;
}
