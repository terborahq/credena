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

use App\Monitoring\CompleteDomainFeed;
use App\Monitoring\FeedAccessDenied;
use App\Monitoring\Sighting;
use Swoole\Coroutine\Http\Client;

return new class implements CompleteDomainFeed {
    private const HOST = 'dbl.urlabuse.com';
    private const MAX_RESPONSE_BYTES = 8192;

    private ?Client $client = null;

    public function __clone(): void
    {
        $this->client = null;
    }

    public function name(): string
    {
        return 'URLAbuse Domain Blocklist';
    }

    public function reference(): string
    {
        return 'https://dbl.urlabuse.com/';
    }

    public function configuration(): string
    {
        return 'Set URLABUSE_DBL_ENABLED=true to check the domain inventory using the public HTTPS lookup API.';
    }

    public function ready(): bool
    {
        return envi('URLABUSE_DBL_ENABLED') === 'true';
    }

    public function check(string $domain): array
    {
        $client = $this->client ??= $this->createClient();
        $body = '';
        $client->set(['write_func' => static function (Client $client, string $chunk) use (&$body): bool {
            if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                return false;
            }
            $body .= $chunk;
            return true;
        }]);
        $received = $client->get('/lookup?rd=' . rawurlencode($domain));
        if (in_array($client->statusCode, [401, 403, 429], true)) {
            throw new FeedAccessDenied('URLAbuse denied or rate-limited the lookup.');
        }
        if (!$received || $client->statusCode !== 200) {
            throw new RuntimeException('URLAbuse lookup failed.');
        }

        $result = json_decode($body, true, 8);
        $listing = $result['attr'] ?? null;
        if (($result['success'] ?? null) !== true || !in_array($listing, ['BLACKLISTED', 'NOTBLACKLISTED'], true)) {
            throw new RuntimeException('URLAbuse returned an unexpected lookup response.');
        }
        if ($listing === 'NOTBLACKLISTED') {
            return [];
        }

        $target = $result['target'] ?? null;
        $target = is_string($target) ? trim(preg_replace('/[\p{C}\p{Z}]+/u', ' ', $target)) : '';
        $note = "URLAbuse DBL listed $domain.";
        if ($target !== '') {
            $note .= ' Reported target: ' . mb_substr($target, 0, 200) . '.';
        }
        return [new Sighting('other', note: $note, commentOnCase: true)];
    }

    private function createClient(): Client
    {
        $client = new Client(self::HOST, 443, true);
        $client->set([
            'connect_timeout' => 5,
            'timeout' => 8,
            'ssl_verify_peer' => true,
            'ssl_verify_host' => true,
            'ssl_host_name' => self::HOST,
            'http_compression' => false,
        ]);
        $client->setHeaders(['Accept' => 'application/json', 'User-Agent' => 'Credena DNS abuse monitoring']);
        return $client;
    }
};
