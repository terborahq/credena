<?php

namespace App\Monitoring;

/**
 * A successful check returns every current sighting for the domain in the
 * categories this module tracks. Transport and access failures must throw.
 */
interface CompleteDomainFeed extends Feed
{
}
