<?php

namespace App\Monitoring;

interface FeedSource
{
    public function name(): string;

    public function reference(): string;

    public function configuration(): string;

    public function ready(): bool;
}
