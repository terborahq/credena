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

use RuntimeException;

final class CzdsInventory
{
    private const AUTH = 'https://account-api.icann.org/api/authenticate';
    private const LINKS = 'https://czds-api.icann.org/czds/downloads/links';

    public function download(string $email, string $password, array $zones, string $directory): iterable
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('Enable the cURL extension in PHP CLI to download CZDS zones.');
        }
        $auth = $this->json(self::AUTH, 'authentication', ['Content-Type: application/json'], [
            'username' => $email, 'password' => $password,
        ]);
        $token = $auth['accessToken'] ?? null;
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9._-]{1,16384}$/D', $token)) {
            throw new RuntimeException('CZDS did not return an access token.');
        }
        $headers = ['Authorization: Bearer ' . $token];
        $links = $this->json(self::LINKS, 'listing approved zones', $headers);
        $approved = [];
        foreach ($links as $link) {
            if (is_string($link)
                && preg_match('~^https://czds(?:-download)?-api\.icann\.org/czds/downloads/([a-z0-9-]+)\.zone$~iD', $link, $match)) {
                $approved[strtolower($match[1])] = $link;
            }
        }
        foreach ($zones as $zone) {
            if (!isset($approved[$zone])) {
                throw new RuntimeException("CZDS did not provide an approved download link for .$zone.");
            }
        }
        $cache = dirname($directory) . '/czds-downloads';
        if (!is_dir($cache) && !@mkdir($cache, 0700)) {
            throw new RuntimeException('Could not create the private CZDS download cache.');
        }
        $now = time();
        foreach (glob("$cache/*.zone.gz") ?: [] as $file) {
            if (filemtime($file) + 2 * ZoneInventory::REFRESH_INTERVAL <= $now) {
                @unlink($file);
            }
        }
        $account = hash('sha256', $email);
        foreach ($zones as $zone) {
            $path = "$directory/$zone.zone.gz";
            $saved = "$cache/$account-$zone.zone.gz";
            $recent = is_file($saved) && filemtime($saved) + ZoneInventory::REFRESH_INTERVAL > $now;
            if ($recent) {
                if (!@link($saved, $path)) {
                    throw new RuntimeException("Could not reuse the CZDS download for .$zone.");
                }
            } else {
                $this->downloadZone($approved[$zone], $zone, $headers, $path);
            }
            // Keep each validated download for the next attempt if another TLD fails.
            yield from self::delegations($path, $zone);
            if (!$recent && ((is_file($saved) && !@unlink($saved)) || !@touch($path) || !@link($path, $saved))) {
                throw new RuntimeException("Could not cache the CZDS download for .$zone.");
            }
        }
    }

    private function downloadZone(string $url, string $zone, array $headers, string $path): void
    {
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new RuntimeException("Could not stage the CZDS download for .$zone.");
        }
        try {
            $options = [CURLOPT_FILE => $file, CURLOPT_MAXFILESIZE_LARGE => 16 * 1024 ** 3];
            $this->request($url, "downloading .$zone", $headers, $options, 1200);
            if (!fflush($file)) {
                throw new RuntimeException("Could not save the CZDS download for .$zone.");
            }
        } finally {
            fclose($file);
        }
    }

    private function json(string $url, string $operation, array $headers, ?array $payload = null): array
    {
        $headers[] = 'Accept: application/json';
        $body = '';
        $options = [
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 262144) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
        }
        $this->request($url, $operation, $headers, $options, 30);
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException("CZDS returned an invalid response while $operation.");
        }
        return $decoded;
    }

    private function request(string $url, string $operation, array $headers, array $options, int $timeout): void
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, $options + [
            CURLOPT_PROTOCOLS_STR => 'HTTPS',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_LOW_SPEED_LIMIT => 1024,
            CURLOPT_LOW_SPEED_TIME => 60,
            CURLOPT_USERAGENT => 'Credena/1.0 (Registry zone inventory)',
        ]);
        $ok = curl_exec($curl) !== false;
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!$ok || $status !== 200) {
            $detail = $status >= 300 ? " (HTTP $status)" : '';
            throw new RuntimeException("CZDS failed while $operation$detail.");
        }
    }

    private static function delegations(string $path, string $zone): iterable
    {
        // CZDS serves a gzip file. Check its trailer as gzgets can reach EOF on a partial gzip.
        $raw = @fopen($path, 'rb');
        if ($raw === false) {
            throw new RuntimeException("Could not read the downloaded CZDS zone for .$zone.");
        }
        try {
            $trailer = fread($raw, 2) === "\x1f\x8b" && fseek($raw, -8, SEEK_END) === 0 ? fread($raw, 8) : false;
        } finally {
            fclose($raw);
        }
        $file = $trailer !== false && strlen($trailer) === 8 ? @gzopen($path, 'rb') : false;
        if ($file === false) {
            throw new RuntimeException("CZDS did not return a gzip zone file for .$zone.");
        }
        $crc = hash_init('crc32b');
        $bytes = 0;
        $soa = null;
        $closed = false;
        $suffix = '.' . $zone;
        try {
            while (($line = @gzgets($file, 1048577)) !== false) {
                $bytes += strlen($line);
                hash_update($crc, $line);
                if (strlen($line) >= 1048576) {
                    throw new RuntimeException("The CZDS zone for .$zone contains an oversized record.");
                }
                $record = trim($line);
                if ($record === '' || $record[0] === ';') {
                    continue;
                }
                $fields = preg_split('/[\t ]+/', $record, 5);
                if ($closed || count($fields) !== 5 || !ctype_digit($fields[1])
                    || !str_ends_with($fields[0], '.') || strcasecmp($fields[2], 'IN') !== 0) {
                    throw new RuntimeException("The CZDS zone for .$zone contains a malformed record.");
                }
                $name = strtolower(substr($fields[0], 0, -1));
                $type = strtoupper($fields[3]);
                if ($type === 'SOA' && $name === $zone) {
                    $record = strtolower(implode(' ', preg_split('/[\t ]+/', $record)));
                    if ($soa === null) {
                        $soa = $record;
                    } elseif ($soa === $record) {
                        $closed = true;
                    } else {
                        throw new RuntimeException("The CZDS zone for .$zone has a mismatched closing SOA.");
                    }
                } elseif ($soa === null || $type === 'SOA') {
                    throw new RuntimeException("The CZDS zone for .$zone did not start with its SOA.");
                } elseif ($type === 'NS') {
                    if (str_contains($name, '\\')) {
                        $name = preg_replace_callback('/\\\\([0-9]{3}|.)/', static function (array $match): string {
                            $letter = strlen($match[1]) === 3 && (int) $match[1] <= 255 ? chr((int) $match[1]) : $match[1];
                            return preg_match('/^[a-z0-9-]$/iD', $letter) ? strtolower($letter) : $match[0];
                        }, $name);
                    }
                    if (ZoneInventory::isDelegation($name, $suffix)) {
                        yield $name;
                    }
                }
            }
            if (!$closed || $trailer !== strrev(hash_final($crc, true)) . pack('V', $bytes)) {
                throw new RuntimeException("The CZDS zone for .$zone is incomplete or corrupt.");
            }
        } finally {
            gzclose($file);
        }
    }
}
