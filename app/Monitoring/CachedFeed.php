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
use Generator;

interface CachedFeed extends FeedSource
{
    /** @return array{string, int} Cache path and download time. */
    public function snapshot(string $key): array;

    /** @return Generator<array{string, Sighting}> */
    public function matches(string $path, Monitoring $inventory, int $revision): Generator;
}
