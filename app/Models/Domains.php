<?php

namespace App\Models;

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

    public static function parse(mixed $input): array
    {
        $input = \App\Lib\Input::text($input, 'Domain names', 10000);
        $parts = preg_split('/[\s,;]+/u', $input, -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts || count($parts) > 100) {
            throw new InvalidArgumentException('Enter between 1 and 100 domain names.');
        }
        return array_values(array_unique(array_map(self::normalize(...), $parts)));
    }
}
