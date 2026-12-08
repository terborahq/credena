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
use UnexpectedValueException;

final class FeedRegistry
{
    /** @return array<string, Feed|CachedFeed> */
    public static function discover(): array
    {
        $feeds = [];
        $load = static fn(string $file) => require $file;
        foreach (glob(dirname(__DIR__, 2) . '/bin/feeds/*.php') ?: [] as $path) {
            $key = basename($path, '.php');
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', $key)) {
                continue;
            }
            $feed = $load($path);
            if (!$feed instanceof Feed && !$feed instanceof CachedFeed) {
                throw new UnexpectedValueException("Feed module $key must return a Feed or CachedFeed.");
            }
            Input::text($feed->name(), 'Feed name', 190);
            $reference = $feed->reference();
            if (strlen($reference) > 255 || !filter_var($reference, FILTER_VALIDATE_URL) || parse_url($reference, PHP_URL_SCHEME) !== 'https') {
                throw new UnexpectedValueException("Feed $key must provide an HTTPS documentation URL.");
            }
            $feeds[$key] = $feed;
        }
        return $feeds;
    }
}
