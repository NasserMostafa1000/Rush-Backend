<?php

namespace Tests\Unit\Cache;

use App\Business\Cache\SmartCache;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SmartCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SmartCache::flushMemory();
        Cache::flush();
        config(['rush.cache.enabled' => true, 'rush.cache.ttl' => 60]);
    }

    public function test_remember_uses_memory_on_second_hit(): void
    {
        $cache = app(SmartCache::class);
        $calls = 0;

        $a = $cache->remember('rush:test:k', function () use (&$calls) {
            $calls++;

            return ['v' => 1];
        });
        $b = $cache->remember('rush:test:k', function () use (&$calls) {
            $calls++;

            return ['v' => 2];
        });

        $this->assertSame(['v' => 1], $a);
        $this->assertSame(['v' => 1], $b);
        $this->assertSame(1, $calls);
    }

    public function test_upsert_patches_only_matching_service(): void
    {
        $cache = app(SmartCache::class);
        $cache->put(SmartCache::CATALOG_SERVICES, [
            ['id' => 1, 'standard_price' => '10.00'],
            ['id' => 2, 'standard_price' => '20.00'],
        ]);

        $cache->upsertListItem(
            SmartCache::CATALOG_SERVICES,
            2,
            ['id' => 2, 'standard_price' => '25.50'],
        );

        $list = $cache->get(SmartCache::CATALOG_SERVICES);
        $this->assertSame('10.00', $list[0]['standard_price']);
        $this->assertSame('25.50', $list[1]['standard_price']);
        $this->assertCount(2, $list);
    }

    public function test_on_order_created_prepends_without_full_rebuild(): void
    {
        $cache = app(SmartCache::class);
        $userId = 9;
        $key = $cache->userOrdersListKey($userId, 'active', '', 1, 20);
        $cache->put($key, [
            'orders' => [
                ['id' => 'OLD1', 'status' => 'awaiting_driver'],
            ],
            'meta' => ['page' => 1, 'per_page' => 20, 'total' => 1, 'has_more' => false],
        ]);

        $cache->onOrderCreated($userId, [
            'id' => 'NEW1',
            'status' => 'pending_payment',
        ]);

        $cached = $cache->get($key);
        $this->assertSame('NEW1', $cached['orders'][0]['id']);
        $this->assertSame('OLD1', $cached['orders'][1]['id']);
        $this->assertSame(2, $cached['meta']['total']);
        $this->assertSame(
            ['id' => 'NEW1', 'status' => 'pending_payment'],
            $cache->getOrder('NEW1'),
        );
    }

    public function test_on_order_updated_moves_between_active_and_history(): void
    {
        $cache = app(SmartCache::class);
        $userId = 3;
        $activeKey = $cache->userOrdersListKey($userId, 'active', '', 1, 20);
        $historyKey = $cache->userOrdersListKey($userId, 'history', '', 1, 20);

        $cache->put($activeKey, [
            'orders' => [['id' => 'O1', 'status' => 'picked_up']],
            'meta' => ['page' => 1, 'per_page' => 20, 'total' => 1, 'has_more' => false],
        ]);
        $cache->put($historyKey, [
            'orders' => [],
            'meta' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'has_more' => false],
        ]);

        $cache->onOrderUpdated($userId, ['id' => 'O1', 'status' => 'delivered']);

        $active = $cache->get($activeKey);
        $history = $cache->get($historyKey);
        $this->assertCount(0, $active['orders']);
        $this->assertSame('O1', $history['orders'][0]['id']);
    }
}
