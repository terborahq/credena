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

use InvalidArgumentException;

final class ReportMetadata
{
    private const SIGNATURE_LIMITS = ['signature_name' => 80, 'signature_role' => 100, 'signature_contact' => 120];
    public const LABELS = [
        'signature_name' => 'Report display name', 'signature_role' => 'Role or team',
        'signature_contact' => 'Work contact', 'registrar_iana_id' => 'Registrar IANA ID', 'period_note' => 'Period note',
    ];

    public static function signatureInput(array $input): array
    {
        $signature = [];
        foreach (array_intersect_key(self::SIGNATURE_LIMITS, $input) as $field => $limit) {
            $label = self::LABELS[$field];
            $value = Input::text($input[$field], $label, $limit, false);
            if ($value !== null && preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value)) {
                throw new InvalidArgumentException("Use a single line for $label.");
            }
            $signature[$field] = $value;
        }
        return $signature;
    }

    public static function registrarIanaId(mixed $value): ?int
    {
        $value = Input::text($value, 'Registrar IANA ID', 10, false);
        if ($value === null) {
            return null;
        }
        if (!preg_match('/^[0-9]+$/D', $value) || (int) $value < 1) {
            throw new InvalidArgumentException('Enter a positive registrar IANA ID.');
        }
        return (int) $value;
    }

    public static function fromAccount(array $account): array
    {
        return array_filter(array_intersect_key($account, self::LABELS), static fn($value) => $value !== null && $value !== '');
    }
}
