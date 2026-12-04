<?php

namespace App\Monitoring;

interface Feed
{
    public function name(): string;

    public function reference(): string;

    public function configuration(): string;

    public function ready(): bool;

    /** @return list<Sighting> */
    public function check(string $domain): array;
}
