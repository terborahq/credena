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

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class Input
{
    public static function text(mixed $value, string $label, int $max, bool $required = true): ?string
    {
        if ($value === null) {
            $value = '';
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            throw new InvalidArgumentException("$label is invalid.");
        }
        $value = trim($value);
        if ($value === '') {
            if ($required) {
                throw new InvalidArgumentException("$label is required.");
            }
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw new InvalidArgumentException("$label must be at most $max characters.");
        }
        return $value;
    }

    public static function choice(mixed $value, array $allowed, string $label): string
    {
        if (!is_string($value) || !array_key_exists($value, $allowed)) {
            throw new InvalidArgumentException("Choose a valid $label.");
        }
        return $value;
    }

    public static function email(mixed $value): string
    {
        $address = self::text($value, 'Email address', 249);
        $at = strrpos($address, '@');
        $domain = $at === false ? false : idn_to_ascii(substr($address, $at + 1), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        $address = $domain ? strtolower(substr($address, 0, $at + 1) . $domain) : '';
        if (strlen($address) > 249 || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }
        return $address;
    }

    public static function dateTime(mixed $value, string $label, ?int $default = null): ?int
    {
        $value = self::text($value, $label, 19, false);
        if ($value === null) {
            return $default;
        }
        $format = strlen($value) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $value || (int) $date->format('Y') < 1970) {
            throw new InvalidArgumentException("Enter a valid UTC date and time for $label.");
        }
        return $date->getTimestamp();
    }

    public static function id(mixed $value, string $label, bool $optional = false): ?int
    {
        if ($optional && ($value === null || $value === '')) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException("Choose a valid $label.");
        }
        return $id;
    }

    public static function jsonList(mixed $value, string $label): ?string
    {
        $value = self::text($value, $label, 60000, false);
        if ($value === null) {
            return null;
        }
        $items = json_decode($value, flags: JSON_INVALID_UTF8_SUBSTITUTE, depth: 32);
        if (!is_array($items)) {
            throw new InvalidArgumentException("$label must be a JSON array.");
        }
        return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
