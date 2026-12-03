<?php

namespace App\Business\Cache;

use App\Business\Cache\Concerns\InvalidatesCache;
use App\Business\Exceptions\ApiException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Central multi-level cache: L1 (APCu/array) → L2 (Redis/store) → L3 (DB callback).
 *
 * Read-through via remember(). Writes populate L1+L2. Invalidation clears both
 * and fans out via transactional outbox for cross-worker L1 purge.
 */
class CacheManager
{
    use InvalidatesCache;

    private const NEGATIVE = '__rush_negative__';

    public function __construct(
        private readonly L1Store $l1,
        private readonly CacheMetrics $metrics,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) config('rush_cache.enabled', true);
    }

    public function get(string $key, ?string $tag = null): mixed
    {
        if (! $this->enabled()) {
            return null;
        }
        $this->assertCacheable($tag);

        $l1 = $this->l1->get($key);
        if ($l1 !== null) {
            $this->metrics->hit('l1');
            return $l1 === self::NEGATIVE ? null : $l1;
        }
        $this->metrics->miss('l1');

        try {
            $l2 = $this->store()->get($key);
        } catch (\Throwable $e) {
            $this->metrics->redisFallback();
            Log::warning('rush.cache.l2_get_failed', ['key' => $key, 'error' => $e->getMessage()]);

            return null;
        }

        if ($l2 !== null) {
            $this->metrics->hit('l2');
            $ttl = $this->ttlFor($tag ?? 'default');
            $this->l1->put($key, $l2, min($ttl, 60));
            $this->metrics->write('l1');

            return $l2 === self::NEGATIVE ? null : $l2;
        }

        $this->metrics->miss('l2');

        return null;
    }

    public function set(string $key, mixed $value, ?int $ttl = null, ?string $tag = null): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->assertCacheable($tag);
        $seconds = $this->withJitter($ttl ?? $this->ttlFor($tag ?? 'default'));

        $this->l1->put($key, $value, $seconds);
        $this->metrics->write('l1');

        try {
            $this->store()->put($key, $value, $seconds);
            $this->metrics->write('l2');
            if ($tag) {
                $this->tagKey($tag, $key, $seconds);
            }
        } catch (\Throwable $e) {
            $this->metrics->redisFallback();
            Log::warning('rush.cache.l2_set_failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Read-through with stampede lock + optional negative caching.
     */
    public function remember(
        string $key,
        callable $callback,
        ?int $ttl = null,
        ?string $tag = null,
        bool $cacheNull = false,
    ): mixed {
        if (! $this->enabled()) {
            return $callback();
        }

        $hit = $this->get($key, $tag);
        if ($hit !== null) {
            return $hit;
        }

        // Re-check after L1 miss might still race — use lock.
        $lockKey = config('rush_cache.namespaces.lock').':'.$key;
        $lockSeconds = (int) config('rush_cache.stampede.lock_seconds', 5);
        $wait = (int) config('rush_cache.stampede.wait_ms', 120) / 1000;

        try {
            $lock = $this->store()->lock($lockKey, $lockSeconds);
            $lock->block($wait);
            $this->metrics->stampedeLock();
        } catch (LockTimeoutException) {
            // Another worker is filling — brief wait then re-read.
            usleep(50000);
            $again = $this->get($key, $tag);
            if ($again !== null) {
                return $again;
            }
            $lock = null;
        } catch (\Throwable) {
            $lock = null;
            $this->metrics->redisFallback();
        }

        try {
            $again = $this->get($key, $tag);
            if ($again !== null) {
                return $again;
            }

            $value = $callback();
            $seconds = $this->withJitter($ttl ?? $this->ttlFor($tag ?? 'default'));

            if ($value === null && $cacheNull) {
                $this->set($key, self::NEGATIVE, (int) config('rush_cache.negative_ttl', 30), $tag);
            } elseif ($value !== null) {
                $this->set($key, $value, $seconds, $tag);
            }

            return $value;
        } finally {
            if (isset($lock) && $lock) {
                try {
                    $lock->release();
                } catch (\Throwable) {
                }
            }
        }
    }

    public function lock(string $name, int $seconds = 5)
    {
        return $this->store()->lock(config('rush_cache.namespaces.lock').':'.$name, $seconds);
    }

    public function ttlFor(string $profile): int
    {
        $map = config('rush_cache.ttl', []);

        return (int) ($map[$profile] ?? $map['default'] ?? 300);
    }

    public function withJitter(int $ttl): int
    {
        if ($ttl <= 1) {
            return max(1, $ttl);
        }
        $pct = max(0, (int) config('rush_cache.ttl_jitter_percent', 15)) / 100;
        $delta = (int) round($ttl * $pct);
        if ($delta <= 0) {
            return $ttl;
        }

        return max(1, $ttl + random_int(-$delta, $delta));
    }

    public function key(string $namespace, string ...$parts): string
    {
        $ns = config('rush_cache.namespaces.'.$namespace, 'rush:'.$namespace);

        return $ns.':'.implode(':', array_map(
            static fn ($p) => str_replace([' ', '/'], ['_', ':'], (string) $p),
            $parts,
        ));
    }

    public function metrics(): array
    {
        return $this->metrics->snapshot();
    }

    public function assertCacheable(?string $tag): void
    {
        if ($tag === null) {
            return;
        }
        $never = config('rush_cache.never_cache', []);
        if (in_array($tag, $never, true)) {
            throw ApiException::make(
                'cache_forbidden',
                "Domain [{$tag}] must not be served from cache.",
                500,
            );
        }
    }

    private function store()
    {
        return Cache::store(config('rush_cache.l2_store'));
    }
}
