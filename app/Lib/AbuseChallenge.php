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

namespace App\Lib;

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\CreateChallengeOptions;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\VerifySolutionOptions;
use InvalidArgumentException;

final class AbuseChallenge
{
    private const MAX_COUNTER = 2500;

    public static function issue(): string
    {
        $secret = bin2hex(random_bytes(32));
        $challenge = self::verifier($secret)->createChallenge(new CreateChallengeOptions(
            algorithm: new Pbkdf2(),
            cost: 3500,
            counter: random_int(800, self::MAX_COUNTER),
            expiresAt: time() + 600,
        ));
        $_SESSION['abuse_challenge'] = ['secret' => $secret, 'signature' => $challenge->signature];
        return $challenge->toJson();
    }

    public static function consume(mixed $value): ?string
    {
        $issued = $_SESSION['abuse_challenge'] ?? null;
        if (!$issued || !is_string($value) || strlen($value) > 4096) {
            return null;
        }
        try {
            $payload = Payload::fromBase64($value);
            $signature = $payload->challenge->signature;
            if ($signature === null || !hash_equals($issued['signature'], $signature)
                || $payload->solution->counter < 0 || $payload->solution->counter > self::MAX_COUNTER
                || !self::verifier($issued['secret'])->verifySolution(new VerifySolutionOptions($payload, new Pbkdf2()))->verified) {
                return null;
            }
        } catch (InvalidArgumentException | \TypeError | \ValueError) {
            return null;
        }

        unset($_SESSION['abuse_challenge']);
        return $signature;
    }

    private static function verifier(string $secret): Altcha
    {
        return new Altcha(hmacSignatureSecret: $secret, hmacKeySignatureSecret: hash_hmac('sha256', 'abuse-proof-key', $secret));
    }
}
