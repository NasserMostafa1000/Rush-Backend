<?php

namespace App\Octane;

use App\Business\Cache\CacheMetrics;
use App\Business\Cache\L1Store;

/**
 * Octane keeps one PHP process alive across many requests, so static arrays
 * would survive between them. Under LSAPI/FPM they were emptied after every
 * request; clearing them here keeps exactly that behaviour (no stale L1 data
 * served by one worker after another worker changed it).
 */
class ResetPerRequestState
{
    public function handle(mixed $event): void
    {
        L1Store::flushMemory();
        CacheMetrics::resetLocal();

        // ForceHttpsForSecureHosts calls URL::forceScheme() per request; start
        // each request without the previous one's scheme, as a fresh process did.
        if (isset($event->sandbox)) {
            $event->sandbox->make('url')->forceScheme(null);
        }
    }
}
