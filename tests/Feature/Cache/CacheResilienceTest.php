<?php

namespace Tests\Feature\Cache;

use App\Business\Cache\CacheManager;
use App\Business\Cache\CacheMetrics;
use App\Business\Cache\L1Store;
use App\Business\Cache\SmartCache;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cache behaviour when Redis is down, and isolation between users.
 */
class CacheResilienceTest extends TestCase
{
    use RefreshDatabase;

    private CacheManager $cache;

    private SmartCache $smart;

    protected function setUp(): void
    {
        parent::setUp();

        L1Store::flushMemory();
        CacheMetrics::resetLocal();
        Cache::flush();

        config([
            'rush_cache.enabled' => true,
            'rush_cache.l2_store' => 'array',
            'rush_cache.l1.driver' => 'array',
            'rush_cache.ttl_jitter_percent' => 0,
            'rush_cache.metrics.enabled' => true,
            'rush_cache.outbox.enabled' => false,
            'cache.default' => 'array',
        ]);

        $this->cache = app(CacheManager::class);
        $this->smart = app(SmartCache::class);
    }

    public function test_redis_downtime_falls_back_to_l1_and_db(): void
    {
        Cache::extend('rush_failing', function () {
            return new Repository(new class implements Store
            {
                public function get($key)
                {
                    throw new \RuntimeException('redis down');
                }

                public function many(array $keys)
                {
                    throw new \RuntimeException('redis down');
                }

                public function put($key, $value, $seconds)
                {
                    throw new \RuntimeException('redis down');
                }

                public function putMany(array $values, $seconds)
                {
                    throw new \RuntimeException('redis down');
                }

                public function increment($key, $value = 1)
                {
                    throw new \RuntimeException('redis down');
                }

                public function decrement($key, $value = 1)
                {
                    throw new \RuntimeException('redis down');
                }

                public function forever($key, $value)
                {
                    throw new \RuntimeException('redis down');
                }

                public function forget($key)
                {
                    throw new \RuntimeException('redis down');
                }

                public function flush()
                {
                    throw new \RuntimeException('redis down');
                }

                public function getPrefix()
                {
                    return 'fail:';
                }

                public function lock($name, $seconds = 0, $owner = null)
                {
                    throw new \RuntimeException('redis down');
                }
            });
        });

        config([
            'cache.stores.rush_failing' => ['driver' => 'rush_failing'],
            'rush_cache.l2_store' => 'rush_failing',
        ]);

        $this->app->forgetInstance(CacheManager::class);
        $cache = app(CacheManager::class);

        $key = 'rush:prod:down:'.uniqid();
        $calls = 0;

        // set() should survive L2 failure (L1 still written).
        $cache->set($key, ['via' => 'l1-only'], 60, 'catalog');
        $this->assertSame(['via' => 'l1-only'], $cache->get($key, 'catalog'));

        L1Store::flushMemory();
        $before = $cache->metrics();

        $value = $cache->remember($key, function () use (&$calls) {
            $calls++;

            return ['via' => 'db-fallback'];
        }, 60, 'catalog');

        $after = $cache->metrics();

        $this->assertSame(['via' => 'db-fallback'], $value);
        $this->assertSame(1, $calls);
        $this->assertGreaterThan($before['redis_fallback'], $after['redis_fallback']);
    }

    public function test_user_data_never_leaks_to_another_user(): void
    {
        $userA = 101;
        $userB = 202;

        $keyA = $this->smart->driverProfileKey($userA);
        $keyB = $this->smart->driverProfileKey($userB);
        $ordersA = $this->smart->userOrdersListKey($userA, 'active', '', 1, 20);
        $ordersB = $this->smart->userOrdersListKey($userB, 'active', '', 1, 20);

        $this->smart->put($keyA, [
            'user_id' => $userA,
            'secret' => 'alice-plate-D-111',
        ], 120);
        $this->smart->put($keyB, [
            'user_id' => $userB,
            'secret' => 'bob-plate-D-222',
        ], 120);
        $this->smart->put($ordersA, [
            'orders' => [['id' => 'ORD-A', 'user_id' => $userA]],
        ], 60);
        $this->smart->put($ordersB, [
            'orders' => [['id' => 'ORD-B', 'user_id' => $userB]],
        ], 60);

        $this->assertSame('alice-plate-D-111', $this->smart->get($keyA)['secret']);
        $this->assertSame('bob-plate-D-222', $this->smart->get($keyB)['secret']);
        $this->assertNotSame($this->smart->get($keyA), $this->smart->get($keyB));
        $this->assertSame('ORD-A', $this->smart->get($ordersA)['orders'][0]['id']);
        $this->assertSame('ORD-B', $this->smart->get($ordersB)['orders'][0]['id']);

        // Invalidating A must not wipe B.
        $this->smart->invalidateDriverProfile($userA);
        $this->assertNull($this->smart->get($keyA));
        $this->assertSame('bob-plate-D-222', $this->smart->get($keyB)['secret']);
        $this->assertSame('ORD-B', $this->smart->get($ordersB)['orders'][0]['id']);

        // Role isolation smoke: driver endpoint still requires driver role.
        $personal = User::factory()->create(['user_role_id' => UserRole::PERSONAL]);
        Sanctum::actingAs($personal);
        $this->getJson('/api/v1/driver/profile')
            ->assertStatus(403)
            ->assertJsonPath('code', 'driver_only');
    }
}
