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

namespace App\Monitoring;

use App\Models\Domains;
use App\Models\Monitoring;
use Generator;
use InvalidArgumentException;

final class NetApiFeed implements CachedFeed
{
    private const ENDPOINT = 'https://netapi.com/api2/?method=compromised&dataset_type=url&format=jsonl';

    private const THREATS = [
        'cert-polska' => ['phishing', 'Phishing listed by CERT Polska'],
        'related-phishing' => ['phishing', 'Possible phishing relationship identified by NetAPI'],
        'sinkhole-ns' => ['malware', 'Malware domain currently listed as sinkholed'],
    ];

    public function name(): string
    {
        return 'NetAPI Compromised Domains';
    }

    public function reference(): string
    {
        return 'https://netapi.com/compromised-urls/';
    }

    public function configuration(): string
    {
        return 'Set NETAPI_ENABLED=true to download the domain list and its evidence twice daily. NetAPI licenses this feed under CC BY 4.0.';
    }

    public function ready(): bool
    {
        return envi('NETAPI_ENABLED') === 'true';
    }

    public function snapshot(string $key): array
    {
        return (new FeedCache())->snapshot($key, self::ENDPOINT, 43200, 'Credena DNS abuse monitoring',
            $this->readDownload(...), extension: 'jsonl');
    }

    /** @param resource $stream */
    private function readDownload($stream): Generator
    {
        $count = 0;
        foreach ($this->entries($stream) as $entry) {
            if (!isset(self::THREATS[$entry['threat_type']])) {
                continue;
            }
            try {
                $domain = Domains::normalize($entry['domain']);
            } catch (InvalidArgumentException) {
                continue;
            }
            $count++;
            yield json_encode([
                'domain' => $domain,
                'threat_type' => $entry['threat_type'],
                'evidence' => $this->evidence($entry['evidence'] ?? null),
                'first_seen' => $this->date($entry['first_seen'] ?? null),
                'last_seen' => $this->date($entry['last_seen'] ?? null),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($count === 0) {
            throw new FeedRefreshFailed('The NetAPI download did not contain recognized domain listings.');
        }
    }

    /** @return Generator<array{string, Sighting}> */
    public function matches(string $path, Monitoring $inventory, int $revision): Generator
    {
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new FeedRefreshFailed('The cached NetAPI feed could not be opened.');
        }
        try {
            $batch = [];
            foreach ($this->entries($stream) as $entry) {
                $batch[] = $entry;
                if (count($batch) === 250) {
                    yield from $this->matchBatch($batch, $inventory, $revision);
                    $batch = [];
                }
            }
            if ($batch) {
                yield from $this->matchBatch($batch, $inventory, $revision);
            }
        } finally {
            fclose($stream);
        }
    }

    private function matchBatch(array $entries, Monitoring $inventory, int $revision): Generator
    {
        $domains = $inventory->matchingDomains($revision, array_unique(array_column($entries, 'domain')));
        foreach ($entries as $entry) {
            $domain = $entry['domain'];
            if (!isset($domains[$domain])) {
                continue;
            }

            $type = $entry['threat_type'];
            [$category, $classification] = self::THREATS[$type];
            $comment = "NetAPI classification: $classification ($type).";
            if ($entry['evidence'] !== null) {
                $comment .= "\nEvidence supplied by NetAPI: " . $entry['evidence'];
            }
            if ($entry['first_seen'] !== null) {
                $comment .= "\nFirst listed by NetAPI: " . $entry['first_seen'] . ' UTC';
            }
            if ($entry['last_seen'] !== null) {
                $comment .= "\nLast confirmed by source: " . $entry['last_seen'] . ' UTC';
            }

            yield [$domain, new Sighting($category, note: $comment, commentOnCase: true)];
        }
    }

    /** @param resource $stream */
    private function entries($stream): Generator
    {
        foreach (FeedCache::lines($stream) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $entry = json_decode($line, true, 16);
            if (!is_string($entry['domain'] ?? null) || !is_string($entry['threat_type'] ?? null)) {
                throw new FeedRefreshFailed('The NetAPI feed contains an invalid JSON Lines record.');
            }
            yield $entry;
        }
    }

    private function evidence(mixed $value): ?string
    {
        return is_string($value) ? (mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $value)), 0, 2000) ?: null) : null;
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) ? $value : null;
    }
}
