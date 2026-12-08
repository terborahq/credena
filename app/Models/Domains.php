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

use App\Lib\Input;
use InvalidArgumentException;

final class Domains
{
    public static function normalize(string $input): string
    {
        $domain = idn_to_ascii(trim($input), IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);
        $domain = $domain === false ? '' : strtolower(rtrim($domain, '.'));
        if (strlen($domain) > 253 || !str_contains($domain, '.') ||
            filter_var($domain, FILTER_VALIDATE_IP) || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new InvalidArgumentException("Enter valid domain names without URLs: $input");
        }
        return $domain;
    }

    public static function tld(mixed $value): string
    {
        $value = Input::text($value, 'TLD', 63, false);
        if ($value === null) {
            return '';
        }
        $ascii = idn_to_ascii(ltrim($value, '.'), IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);
        if (!$ascii || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $ascii)) {
            throw new InvalidArgumentException('Enter a valid TLD, such as example.');
        }
        return strtolower($ascii);
    }

    public static function parse(mixed $input): array
    {
        $input = Input::text($input, 'Domain names', 10000);
        $parts = preg_split('/[\s,;]+/u', $input, -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts || count($parts) > 100) {
            throw new InvalidArgumentException('Enter between 1 and 100 domain names.');
        }
        return array_values(array_unique(array_map(self::normalize(...), $parts)));
    }
}
