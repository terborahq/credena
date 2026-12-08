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

use App\Models\Monitoring;
use RuntimeException;
use Throwable;

final class ZoneInventory
{
    public const REFRESH_INTERVAL = 86400;
    private const CACHE_DIR = __DIR__ . '/../../var/zones';

    public function __construct(private Monitoring $inventory)
    {
    }

    public function refresh(array $settings): ?int
    {
        $source = $settings['source'];
        $provider = match ($source) {
            'registry_axfr' => 'axfr',
            'registry_czds' => 'czds',
            default => null,
        };
        if ($provider === null) {
            return null;
        }
        $cacheId = $settings[$provider . '_cache_id'];
        if ($cacheId !== null && !$settings[$provider . '_pending'] && self::fresh($provider, $settings, self::CACHE_DIR . "/$source-$cacheId")) {
            return null;
        }
        if ($provider === 'czds' && $settings['czds_email'] === null) {
            throw new RuntimeException('Save your ICANN CZDS credentials in Settings to start importing approved zones.');
        }

        self::prune($source, $cacheId);
        $cacheId = bin2hex(random_bytes(16));
        $directory = self::CACHE_DIR . "/$source-$cacheId";
        if (!@mkdir($directory, 0700, true)) {
            throw new RuntimeException('Could not create the private zone cache directory.');
        }
        try {
            $path = $directory . '/delegations';
            self::stageDelegations($path, $this->download($source, $settings, $directory));
            $fingerprint = hash_file('sha256', $path);
            if ($fingerprint === false) {
                throw new RuntimeException('Could not read the staged zone inventory.');
            }
            // The cache is published only when the new inventory and its cache ID commit together.
            $count = $this->inventory->replaceZoneInventory($source, (int) $settings['revision'], $cacheId, $fingerprint, self::readDelegations($path));
        } catch (Throwable $error) {
            self::remove($directory);
            throw $error;
        }
        @unlink($path);
        self::prune($source, $cacheId);
        return $count;
    }

    private static function fresh(string $provider, array $settings, string $directory): bool
    {
        $cutoff = time() - self::REFRESH_INTERVAL;
        if (!is_dir($directory) || (int) $settings[$provider . '_refreshed_at'] <= $cutoff) {
            return false;
        }
        if ($provider === 'czds') {
            foreach (explode(', ', $settings['registry_tlds']) as $zone) {
                $path = "$directory/$zone.zone.gz";
                if (!is_file($path) || filemtime($path) <= $cutoff) {
                    return false;
                }
            }
        }
        return true;
    }

    private function download(string $source, array $settings, string $directory): iterable
    {
        if ($source === 'registry_axfr') {
            return (new AxfrInventory())->download($settings['axfr_ip'], AxfrInventory::zones($settings['axfr_zones']), $directory);
        }
        $credentials = $this->inventory->czdsCredentials();
        if ($credentials === null) {
            throw new RuntimeException('Save your ICANN CZDS credentials in Settings to start importing approved zones.');
        }
        $email = $credentials['email'];
        $password = CzdsCredentials::decrypt($credentials['password_ciphertext'], $email);
        return (new CzdsInventory())->download($email, $password, explode(', ', $settings['registry_tlds']), $directory);
    }

    private static function stageDelegations(string $path, iterable $domains): void
    {
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new RuntimeException('Could not stage the delegated names.');
        }
        try {
            foreach ($domains as $domain) {
                if (fwrite($file, $domain . "\n") !== strlen($domain) + 1) {
                    throw new RuntimeException('Could not write the staged zone inventory.');
                }
            }
            if (!fflush($file)) {
                throw new RuntimeException('Could not save the staged zone inventory.');
            }
        } finally {
            fclose($file);
        }
    }

    private static function readDelegations(string $path): iterable
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Could not open the staged zone inventory.');
        }
        try {
            while (($line = fgets($file)) !== false) {
                yield rtrim($line, "\n");
            }
            if (!feof($file)) {
                throw new RuntimeException('Could not read the staged zone inventory.');
            }
        } finally {
            fclose($file);
        }
    }

    private static function remove(string $directory): void
    {
        foreach (glob("$directory/*") ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    }

    private static function prune(string $source, ?string $cacheId): void
    {
        foreach (glob(self::CACHE_DIR . "/$source-*", GLOB_ONLYDIR) ?: [] as $directory) {
            if (basename($directory) !== "$source-$cacheId") {
                self::remove($directory);
            }
        }
    }

    public static function isDelegation(string $name, string $suffix): bool
    {
        return str_ends_with($name, $suffix) && !str_contains(substr($name, 0, -strlen($suffix)), '.')
            && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
    }
}
