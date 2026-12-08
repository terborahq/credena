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

use App\Lib\Input;
use App\Models\Catalog;
use InvalidArgumentException;

final readonly class Sighting
{
    public function __construct(
        public string $category,
        public ?string $url = null,
        public ?string $note = null,
        public bool $commentOnCase = false,
    ) {
        Input::choice($category, Catalog::CATEGORIES, 'threat category');
        if ($url !== null && !self::validUrl($url)) {
            throw new InvalidArgumentException('A sighting URL must be a valid HTTP or HTTPS URL.');
        }
        Input::text($note, 'Sighting note', 4000, false);
    }

    public static function validUrl(string $url): bool
    {
        return strlen($url) <= 16384 && preg_match('/[\p{Z}\p{C}]/u', $url) === 0
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true);
    }
}
