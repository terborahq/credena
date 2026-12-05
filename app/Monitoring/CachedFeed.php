<?php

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
