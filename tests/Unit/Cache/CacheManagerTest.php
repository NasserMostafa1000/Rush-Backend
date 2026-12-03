<?php

namespace Tests\Unit\Cache;

use App\Business\Cache\CacheManager;
use App\Business\Cache\L1Store;
use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CacheManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        L1Store::flushMemory();
        Cache::flush();
        config([
            'rush_cache.enabled' => true,
            'rush_cache.l2_store' => 'array',
            'rush_cache.l1.driver' => 'array',
            'rush_cache.ttl_jitter_percent' => 0,
            'cache.default' => 'array',
        ]);
    }

    public function test_read_through_l1_then_l2(): void
    {
        /** @var CacheManager $cache */
        $cache = app(CacheManager::class);
        $calls = 0;

        $a = $cache->remember('rush:app:demo', function () use (&$calls) {
            $calls++;

            return ['ok' => true];
        }, 60, 'catalog');

        L1Store::flushMemory();

        $b = $cache->remember('rush:app:demo', function () use (&$calls) {
            $calls++;

            return ['ok' => false];
        }, 60, 'catalog');

        $this->assertSame(['ok' => true], $a);
        $this->assertSame(['ok' => true], $b);
        $this->assertSame(1, $calls);
    }

    public function test_never_cache_domains_are_rejected(): void
    {
        $this->expectException(ApiException::class);
        app(CacheManager::class)->get('rush:wallet:x', 'wallet_balance');
    }

    public function test_invalidate_clears_key(): void
    {
        $cache = app(CacheManager::class);
        $cache->set('rush:app:x', ['v' => 1], 60, 'catalog');
        $cache->invalidate(['rush:app:x']);
        $this->assertNull($cache->get('rush:app:x'));
    }

    public function test_ttl_jitter_stays_near_base_when_zero(): void
    {
        $cache = app(CacheManager::class);
        $this->assertSame(100, $cache->withJitter(100));
    }

    public function test_smart_cache_still_patches_lists(): void
    {
        $cache = app(SmartCache::class);
        $cache->put(SmartCache::CATALOG_SERVICES, [
            ['id' => 1, 'standard_price' => '10.00'],
        ]);
        $cache->upsertListItem(
            SmartCache::CATALOG_SERVICES,
            1,
            ['id' => 1, 'standard_price' => '12.00'],
        );
        $this->assertSame('12.00', $cache->get(SmartCache::CATALOG_SERVICES)[0]['standard_price']);
    }
}
