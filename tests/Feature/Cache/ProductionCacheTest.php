<?php

namespace Tests\Feature\Cache;

use App\Business\Cache\CacheManager;
use App\Business\Cache\CacheMetrics;
use App\Business\Cache\L1Store;
use App\Business\Cache\SmartCache;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Production acceptance scenarios for Rush multi-level cache (L1 → L2 → L3).
 */
class ProductionCacheTest extends TestCase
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

    public function test_l1_hit(): void
    {
        $key = 'rush:prod:l1:'.uniqid();
        $calls = 0;

        $first = $this->cache->remember($key, function () use (&$calls) {
            $calls++;

            return ['layer' => 'db', 'n' => 1];
        }, 60, 'catalog');

        $before = $this->cache->metrics();

        $second = $this->cache->remember($key, function () use (&$calls) {
            $calls++;

            return ['layer' => 'db', 'n' => 99];
        }, 60, 'catalog');

        $after = $this->cache->metrics();

        $this->assertSame(['layer' => 'db', 'n' => 1], $first);
        $this->assertSame(['layer' => 'db', 'n' => 1], $second);
        $this->assertSame(1, $calls);
        $this->assertGreaterThan($before['hit:l1'], $after['hit:l1']);
    }

    public function test_l2_hit_after_l1_flush(): void
    {
        $key = 'rush:prod:l2:'.uniqid();
        $calls = 0;

        $this->cache->remember($key, function () use (&$calls) {
            $calls++;

            return ['from' => 'l3'];
        }, 60, 'catalog');

        L1Store::flushMemory();
        $before = $this->cache->metrics();

        $value = $this->cache->remember($key, function () use (&$calls) {
            $calls++;

            return ['from' => 'should-not-run'];
        }, 60, 'catalog');

        $after = $this->cache->metrics();

        $this->assertSame(['from' => 'l3'], $value);
        $this->assertSame(1, $calls);
        $this->assertGreaterThan($before['hit:l2'], $after['hit:l2']);
        // L2 promote repopulates L1
        $this->assertNotNull(app(L1Store::class)->get($key));
    }

    public function test_data_shared_between_two_php_processes(): void
    {
        $dir = storage_path('framework/cache/prod-cross-'.uniqid('', true));
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        config([
            'cache.default' => 'file',
            'cache.stores.file.driver' => 'file',
            'cache.stores.file.path' => $dir,
            'rush_cache.l2_store' => 'file',
        ]);

        // Rebuild manager against file L2.
        $this->app->forgetInstance(CacheManager::class);
        $this->app->forgetInstance(SmartCache::class);
        $this->app->forgetInstance(L1Store::class);
        $cache = app(CacheManager::class);

        $key = 'rush:prod:cross:'.uniqid();
        $payload = ['owner' => 'process-A', 'nonce' => bin2hex(random_bytes(8))];
        $cache->set($key, $payload, 120, 'catalog');
        L1Store::flushMemory();

        $script = <<<'PHP'
<?php
require $argv[1];
$app = require $argv[2];
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$config = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
foreach ($config as $k => $v) {
    config([$k => $v]);
}
$app->forgetInstance(App\Business\Cache\CacheManager::class);
$app->forgetInstance(App\Business\Cache\L1Store::class);
App\Business\Cache\L1Store::flushMemory();
$value = $app->make(App\Business\Cache\CacheManager::class)->get($argv[4], 'catalog');
echo json_encode($value, JSON_THROW_ON_ERROR);
PHP;

        $scriptPath = $dir.DIRECTORY_SEPARATOR.'child_read.php';
        file_put_contents($scriptPath, $script);

        $configJson = json_encode([
            'cache.default' => 'file',
            'cache.stores.file.driver' => 'file',
            'cache.stores.file.path' => $dir,
            'rush_cache.enabled' => true,
            'rush_cache.l2_store' => 'file',
            'rush_cache.l1.driver' => 'array',
            'rush_cache.ttl_jitter_percent' => 0,
        ], JSON_THROW_ON_ERROR);

        $cmd = [
            PHP_BINARY,
            $scriptPath,
            base_path('vendor/autoload.php'),
            base_path('bootstrap/app.php'),
            $configJson,
            $key,
        ];

        $descriptor = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptor, $pipes, base_path(), [
            'APP_ENV' => 'testing',
            'CACHE_STORE' => 'file',
        ]);
        $this->assertIsResource($proc);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $this->assertSame(0, $code, "Child process failed: {$stderr}");
        $decoded = json_decode((string) $stdout, true);
        $this->assertSame($payload, $decoded, "Child stdout={$stdout}");
    }

    public function test_invalidation_after_vehicle_update(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'login_provider_name' => 'phone',
            'phone' => '971508880001',
            'user_type' => 'driver',
            'name' => 'Cache Captain',
        ])->assertCreated();

        $driver = User::query()->where('phone', '971508880001')->firstOrFail();
        Sanctum::actingAs($driver);

        $profileKey = $this->smart->driverProfileKey((int) $driver->id);
        $this->smart->put($profileKey, [
            'verification_status' => 'approved',
            'vehicle' => [
                'model' => 'Old Model',
                'plate_number' => 'D-0000',
                'transportation' => 'car',
            ],
        ], 120);

        $this->assertNotNull($this->smart->get($profileKey));

        $this->post('/api/v1/driver/vehicle', [
            'transportation' => 'motorcycle',
            'model' => 'Bajaj Boxer 150',
            'color' => 'Black',
            'plate_number' => 'D-48242',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('driver.vehicle.model', 'Bajaj Boxer 150')
            ->assertJsonPath('driver.vehicle.transportation', 'motorcycle');

        // Stale snapshot must be gone; present() may repopulate with the new vehicle.
        $cached = $this->smart->get($profileKey);
        if (is_array($cached)) {
            $this->assertSame('Bajaj Boxer 150', $cached['vehicle']['model'] ?? null);
            $this->assertSame('D-48242', $cached['vehicle']['plate_number'] ?? null);
        }

        // Fresh present() is available from API (L3), not stale cache.
        $this->getJson('/api/v1/driver/profile')
            ->assertOk()
            ->assertJsonPath('driver.vehicle.plate_number', 'D-48242');

        $this->assertDatabaseHas('driver_vehicles', [
            'user_id' => $driver->id,
            'plate_number' => 'D-48242',
            'service_transportation_id' => ServiceTransportation::MOTORCYCLE,
            'is_current' => true,
        ]);
    }

    public function test_ttl_expiry(): void
    {
        $key = 'rush:prod:ttl:'.uniqid();
        $this->cache->set($key, ['alive' => true], 1, 'catalog');
        $this->assertSame(['alive' => true], $this->cache->get($key, 'catalog'));

        sleep(2);
        L1Store::flushMemory(); // force L2 read path if L1 already expired

        $this->assertNull($this->cache->get($key, 'catalog'));
    }
}
