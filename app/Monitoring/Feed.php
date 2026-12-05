<?php

namespace App\Monitoring;

interface Feed extends FeedSource
{
    /** @return list<Sighting> */
    public function check(string $domain): array;
}
