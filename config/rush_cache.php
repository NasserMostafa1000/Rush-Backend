<?php

/**
 * Rush multi-level cache policy (L1 process/APCu → L2 Redis → L3 DB).
 *
 * NEVER put payment decisions, order accept races, or wallet balances behind
 * a stale read — those domains are listed under never_cache.
 */
return [
    'enabled' => (bool) env('RUSH_CACHE_ENABLED', true),

    /*
    | L2 store name from config/cache.php. Prefer redis in production.
    | Falls back to CACHE_STORE when redis is unavailable.
    */
    'l2_store' => env('RUSH_CACHE_L2_STORE', env('CACHE_STORE', 'file') === 'redis' ? 'redis' : env('CACHE_STORE', 'file')),

    'l1' => [
        'driver' => env('RUSH_CACHE_L1', function_exists('apcu_fetch') ? 'apcu' : 'array'),
        'prefix' => env('RUSH_CACHE_L1_PREFIX', 'rush:l1:'),
    ],

    'timeout_ms' => (int) env('RUSH_CACHE_TIMEOUT_MS', 80),
    'retries' => (int) env('RUSH_CACHE_RETRIES', 1),

    /** ± percent jitter applied to every positive TTL (avalanche protection). */
    'ttl_jitter_percent' => (int) env('RUSH_CACHE_TTL_JITTER', 15),

    /** Negative cache TTL for empty/miss results (penetration protection). */
    'negative_ttl' => (int) env('RUSH_CACHE_NEGATIVE_TTL', 30),

    'stampede' => [
        'lock_seconds' => (int) env('RUSH_CACHE_LOCK_SECONDS', 5),
        'wait_ms' => (int) env('RUSH_CACHE_LOCK_WAIT_MS', 120),
    ],

    /*
    | Named TTL profiles (seconds). Used by CacheManager::ttlFor().
    */
    'ttl' => [
        'default' => (int) env('RUSH_CACHE_TTL', 300),
        'catalog' => 600,
        'settings' => 300,
        'profile' => 120,
        'pricing' => 180,
        'order_snapshot' => 60,
        'order_list' => 45,
        'driver_availability' => 15,
        'nearby_drivers' => 8,
        'shipment_status' => 20,
        'active_shipments' => 15,
        'driver_location' => 5,
        'metrics' => 30,
        'negative' => 30,
    ],

    /*
    | Logical Redis key namespaces (prefix + purpose). GEO/locks/rate-limit
    | stay outside the application cache store when possible.
    */
    'namespaces' => [
        'app' => 'rush:app',
        'geo' => 'rush:geo',
        'lock' => 'rush:lock',
        'rate' => 'rush:rate',
        'tmp' => 'rush:tmp',
        'jobs' => 'rush:jobs',
        'tags' => 'rush:tag',
        'outbox' => 'rush:outbox',
        'metrics' => 'rush:metrics',
    ],

    /*
    | Domains that must always hit the database (or dedicated realtime path).
    | CacheManager::assertCacheable() throws if these tags are requested.
    */
    'never_cache' => [
        'wallet_balance',
        'payout',
        'payment',
        'order_accept',
        'order_assign',
        'cod_settlement',
    ],

    'outbox' => [
        'enabled' => (bool) env('RUSH_CACHE_OUTBOX', true),
        'batch' => (int) env('RUSH_CACHE_OUTBOX_BATCH', 100),
    ],

    'metrics' => [
        'enabled' => (bool) env('RUSH_CACHE_METRICS', true),
    ],
];
