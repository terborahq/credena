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

use Generator;

final class FeedCache
{
    private const MAX_BYTES = 64 * 1024 * 1024;

    /** @return array{string, int} Cached data file path and download time. */
    public function snapshot(string $key, string $endpoint, int $interval, string $userAgent, callable $read, ?string $redirectPrefix = null, string $extension = 'urls'): array
    {
        $directory = dirname(__DIR__, 2) . '/var/feeds';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new FeedRefreshFailed('The feed cache directory could not be created.');
        }
        $path = "$directory/$key.$extension";
        $attempt = "$directory/$key.attempt";
        clearstatcache();
        $downloadedAt = is_file($path) ? filemtime($path) : false;
        if ($downloadedAt !== false && $downloadedAt + $interval > time()) {
            return [$path, $downloadedAt];
        }
        if (is_file($attempt) && filemtime($attempt) + $interval > time()) {
            throw new FeedRefreshFailed('The previous download failed. The next attempt can run after the refresh interval.');
        }
        if (!extension_loaded('curl')) {
            throw new FeedRefreshFailed('Enable the cURL extension in PHP CLI for downloaded feeds.');
        }

        // Track attempts as well as successful downloads so a failing endpoint is not hammered by cron.
        if (!@touch($attempt)) {
            throw new FeedRefreshFailed('The feed download attempt could not be recorded.');
        }
        $download = tmpfile();
        $staged = @tempnam($directory, 'feed-');
        if ($download === false || $staged === false) {
            if (is_resource($download)) {
                fclose($download);
            }
            if ($staged !== false) {
                unlink($staged);
            }
            throw new FeedRefreshFailed('A temporary feed file could not be created.');
        }
        try {
            $this->download($endpoint, $userAgent, $download, $redirectPrefix);
            rewind($download);
            $output = @fopen($staged, 'wb');
            if ($output === false) {
                throw new FeedRefreshFailed('The temporary feed cache could not be opened.');
            }
            try {
                foreach ($read($download) as $line) {
                    if (fwrite($output, $line . "\n") !== strlen($line) + 1) {
                        throw new FeedRefreshFailed('The feed cache could not be written.');
                    }
                }
                if (!fflush($output)) {
                    throw new FeedRefreshFailed('The feed cache could not be saved.');
                }
            } finally {
                fclose($output);
            }

            $downloadedAt = time();
            if (!@touch($staged, $downloadedAt) || !@rename($staged, $path)) {
                throw new FeedRefreshFailed('The refreshed feed cache could not be published.');
            }
            return [$path, $downloadedAt];
        } finally {
            fclose($download);
            if (is_file($staged)) {
                unlink($staged);
            }
        }
    }

    /** @param resource $stream */
    public static function lines($stream): Generator
    {
        $first = true;
        while (($line = fgets($stream, 65538)) !== false) {
            if (strlen($line) > 65536 || str_contains($line, "\0") || !mb_check_encoding($line, 'UTF-8')) {
                throw new FeedRefreshFailed('The feed contains an invalid or oversized line.');
            }
            if ($first && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
            }
            $first = false;
            yield rtrim($line, "\r\n");
        }
        if (!feof($stream)) {
            throw new FeedRefreshFailed('The feed file could not be read.');
        }
    }

    /** @param resource $stream */
    private function download(string $endpoint, string $userAgent, $stream, ?string $redirectPrefix): void
    {
        [$status, $success, $bytes, $redirect] = $this->request($endpoint, $userAgent, $stream);
        if ($redirectPrefix !== null && is_string($redirect) && str_starts_with($redirect, $redirectPrefix)
            && in_array($status, [301, 302, 303, 307, 308], true)) {
            // Use a new GET to the signed URL, with no referrer or credentials copied from the first request.
            if (!ftruncate($stream, 0) || !rewind($stream)) {
                throw new FeedRefreshFailed('The temporary download could not be reset.');
            }
            [$status, $success, $bytes] = $this->request($redirect, $userAgent, $stream);
        }
        // Download endpoints may contain an access key. Keep their URLs out of diagnostics.
        if ($status === 401 || $status === 403 || $status === 429) {
            throw new FeedRefreshFailed("The feed provider rejected or rate-limited the download (HTTP $status).");
        }
        if (!$success || $status !== 200 || $bytes === 0) {
            throw new FeedRefreshFailed('The feed download failed or exceeded the size limit.');
        }
    }

    /** @param resource $stream */
    private function request(string $endpoint, string $userAgent, $stream): array
    {
        $bytes = 0;
        $location = null;
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS_STR => 'HTTPS',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $location = null;
                } elseif (strncasecmp($line, 'Location:', 9) === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($stream, &$bytes): int {
                $bytes += strlen($chunk);
                return $bytes <= self::MAX_BYTES ? (int) fwrite($stream, $chunk) : 0;
            },
        ]);
        $success = curl_exec($curl) !== false;
        return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $success, $bytes, $location];
    }
}
