<?php

namespace App\Business\Cache;

use Illuminate\Support\Facades\Cache;

/**
 * Lightweight counters for hit/miss/latency (stored in L2 when available).
 */
class CacheMetrics
{
    /** @var array<string, int> In-process fallback when L2 metrics store is down. */
    private static array $local = [];

    public function __construct(
        private readonly bool $enabled = true,
    ) {
    }

    /** @internal testing */
    public static function resetLocal(): void
    {
        self::$local = [];
    }

    public function hit(string $layer): void
    {
        $this->incr("hit:$layer");
    }

    public function miss(string $layer): void
    {
        $this->incr("miss:$layer");
    }

    public function write(string $layer): void
    {
        $this->incr("write:$layer");
    }

    public function invalidation(): void
    {
        $this->incr('invalidation');
    }

    public function stampedeLock(): void
    {
        $this->incr('stampede_lock');
    }

    public function redisFallback(): void
    {
        $this->incr('redis_fallback');
    }

    /**
     * @return array<string, int|float|string>
     */
    public function snapshot(): array
    {
        $keys = [
            'hit:l1', 'miss:l1', 'hit:l2', 'miss:l2', 'write:l1', 'write:l2',
            'invalidation', 'stampede_lock', 'redis_fallback',
        ];
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = (int) $this->read($k);
        }

        $l1Total = $out['hit:l1'] + $out['miss:l1'];
        $l2Total = $out['hit:l2'] + $out['miss:l2'];
        $out['l1_hit_ratio'] = $l1Total > 0 ? round($out['hit:l1'] / $l1Total, 4) : 0;
        $out['l2_hit_ratio'] = $l2Total > 0 ? round($out['hit:l2'] / $l2Total, 4) : 0;
        $out['l1_driver'] = config('rush_cache.l1.driver');
        $out['l2_store'] = config('rush_cache.l2_store');

        return $out;
    }

    private function incr(string $metric): void
    {
        if (! $this->enabled || ! config('rush_cache.metrics.enabled', true)) {
            return;
        }
        $key = config('rush_cache.namespaces.metrics').':'.$metric;
        try {
            Cache::store(config('rush_cache.l2_store'))->increment($key);
        } catch (\Throwable) {
            // Keep counting in-process so Redis outages still show fallbacks.
            self::$local[$metric] = (self::$local[$metric] ?? 0) + 1;
        }
    }

    private function read(string $metric): mixed
    {
        $local = self::$local[$metric] ?? 0;
        $key = config('rush_cache.namespaces.metrics').':'.$metric;
        try {
            return (int) Cache::store(config('rush_cache.l2_store'))->get($key, 0) + $local;
        } catch (\Throwable) {
            return $local;
        }
    }
}
