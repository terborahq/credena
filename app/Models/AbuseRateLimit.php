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

namespace App\Models;

use PDO;

final class AbuseRateLimit extends Store
{
    public static function client(): string
    {
        $address = inet_pton(get_client_ip());
        if ($address === false) {
            return 'unknown';
        }
        if (strlen($address) === 16 && str_starts_with($address, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($address, -4);
        }
        return substr($address, 0, 8);
    }

    public function consume(string $scope, string $value, int $max, int $window): int
    {
        $now = time();
        $end = (intdiv($now, $window) + 1) * $window;
        $bucket = hash('sha256', "$scope\0$value");
        if (random_int(1, 64) === 1) {
            $this->query('DELETE FROM public_abuse_limits WHERE expires_at <= ?', [$now]);
        }
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $upsert = $mysql ? 'ON DUPLICATE KEY UPDATE attempts = attempts + 1'
            : 'ON CONFLICT (expires_at, bucket) DO UPDATE SET attempts = public_abuse_limits.attempts + 1';
        return $this->transaction(function () use ($end, $bucket, $upsert, $max, $now) {
            $this->query('INSERT INTO public_abuse_limits (expires_at, bucket, attempts) VALUES (?, ?, 1) ' . $upsert, [$end, $bucket]);
            $attempts = (int) $this->query('SELECT attempts FROM public_abuse_limits WHERE expires_at = ? AND bucket = ?',
                [$end, $bucket])->fetchColumn();
            return $attempts <= $max ? 0 : $end - $now;
        });
    }
}
