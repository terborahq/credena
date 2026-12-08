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

use InvalidArgumentException;
use RuntimeException;

final class CzdsCredentials
{
    private const KEY_FILE = __DIR__ . '/../../var/czds.key';
    private const CIPHER = 'aes-256-gcm';

    public static function encrypt(mixed $password, string $email): ?string
    {
        if ($password === '') {
            return null;
        }
        if (!is_string($password) || strlen($password) > 1024 || !mb_check_encoding($password, 'UTF-8')) {
            throw new InvalidArgumentException('Enter a valid CZDS password.');
        }
        $nonce = random_bytes(12);
        $encrypted = openssl_encrypt($password, self::CIPHER, self::key(true), OPENSSL_RAW_DATA, $nonce, $tag, $email);
        if ($encrypted === false) {
            throw new RuntimeException('Could not protect the CZDS password.');
        }
        return base64_encode($nonce . $tag . $encrypted);
    }

    public static function decrypt(string $ciphertext, string $email): string
    {
        $bytes = base64_decode($ciphertext, true);
        $password = $bytes !== false && strlen($bytes) > 28
            ? openssl_decrypt(substr($bytes, 28), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16), $email)
            : false;
        if ($password === false) {
            throw new RuntimeException('The saved CZDS password could not be read. Re-enter it in Settings.');
        }
        return $password;
    }

    private static function key(bool $create = false): string
    {
        if ($create && !is_file(self::KEY_FILE)) {
            $key = random_bytes(32);
            $temporary = @tempnam(dirname(self::KEY_FILE), 'czds-key-');
            if ($temporary === false) {
                throw new RuntimeException('Could not create the CZDS encryption key.');
            }
            try {
                if (dirname($temporary) !== realpath(dirname(self::KEY_FILE)) || !chmod($temporary, 0600)
                    || file_put_contents($temporary, $key) !== strlen($key)) {
                    throw new RuntimeException('Could not save the CZDS encryption key.');
                }
                // Publish only a complete key. Another settings request may have created it first.
                @link($temporary, self::KEY_FILE);
            } finally {
                unlink($temporary);
            }
        }
        $key = @file_get_contents(self::KEY_FILE, length: 33);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('The CZDS encryption key is unavailable.');
        }
        return $key;
    }
}
