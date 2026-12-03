<?php

namespace App\Console\Commands;

use App\Business\Cache\CacheManager;
use App\Business\Cache\SmartCache;
use App\Business\Services\CatalogService;
use App\Business\Services\LegalContentService;
use App\Business\Services\LoyaltyService;
use Illuminate\Console\Command;

class WarmRushCacheCommand extends Command
{
    protected $signature = 'rush:cache-warm';

    protected $description = 'Warm high-traffic Rush catalogs into L1/L2 cache';

    public function handle(
        CatalogService $catalog,
        LoyaltyService $loyalty,
        LegalContentService $legal,
        CacheManager $cache,
    ): int {
        $this->info('Warming Rush cache…');

        $catalog->services();
        $catalog->deliveryPreferences();
        $catalog->deliverySpeeds();
        $catalog->transportations();
        $loyalty->info();
        $legal->warmAll();

        // Explicit settings snapshot
        $cache->remember(
            $cache->key('app', 'settings', 'driver_earnings'),
            fn () => app(\App\Business\Services\DriverEarningsSettingsService::class)->current(),
            $cache->ttlFor('settings'),
            'settings',
        );

        $this->info('Warmed: services, preferences, speeds, transportations, loyalty, legal, settings');
        $this->line('Keys use namespaces from config/rush_cache.php');

        return self::SUCCESS;
    }
}
