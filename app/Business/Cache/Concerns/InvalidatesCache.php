<?php

namespace App\Business\Cache\Concerns;

use App\Business\Cache\CacheInvalidationOutbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Key, tag and cross-worker cache invalidation.
 */
trait InvalidatesCache
{
    public function forget(string $key): void
    {
        $this->l1->forget($key);
        try {
            $this->store()->forget($key);
        } catch (\Throwable $e) {
            $this->metrics->redisFallback();
        }
        $this->metrics->invalidation();
    }

    /**
     * @param  list<string>  $keys
     */
    public function forgetMany(array $keys): void
    {
        foreach ($keys as $key) {
            $this->forget($key);
        }
    }

    public function flushByTag(string $tag): void
    {
        $indexKey = config('rush_cache.namespaces.tags').':'.$tag;
        try {
            $keys = $this->store()->get($indexKey, []);
            if (is_array($keys)) {
                $this->forgetMany(array_values($keys));
            }
            $this->store()->forget($indexKey);
        } catch (\Throwable $e) {
            $this->metrics->redisFallback();
            Log::warning('rush.cache.flush_tag_failed', ['tag' => $tag, 'error' => $e->getMessage()]);
        }
        $this->metrics->invalidation();
    }

    /**
     * Invalidate keys (+ tags) after a successful DB write.
     * Uses transactional outbox so L1 fan-out is not lost.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $tags
     */
    public function invalidate(array $keys = [], array $tags = [], bool $useOutbox = true): void
    {
        $keys = array_values(array_unique($keys));
        $tags = array_values(array_unique($tags));

        // Always drop L1+L2 on this worker so the next read cannot serve stale
        // data (critical inside DB transactions / RefreshDatabase tests).
        if ($keys !== []) {
            $this->forgetMany($keys);
        }
        foreach ($tags as $tag) {
            $this->flushByTag($tag);
        }

        $broadcast = function () use ($keys) {
            $this->broadcastL1Purge($keys);
        };

        if ($useOutbox && config('rush_cache.outbox.enabled', true) && DB::transactionLevel() > 0) {
            // Outbox fans out L1 purge to other workers after commit.
            CacheInvalidationOutbox::queue($keys, $tags);
            DB::afterCommit($broadcast);

            return;
        }

        $broadcast();
    }

    /**
     * @param  list<string>  $keys
     */
    private function broadcastL1Purge(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        try {
            // Pub/sub channel — workers that subscribe clear L1. Safe no-op if Redis down.
            Cache::store(config('rush_cache.l2_store'))->getStore();
            if (class_exists(\Illuminate\Support\Facades\Redis::class)) {
                \Illuminate\Support\Facades\Redis::publish('rush:cache:invalidate', json_encode([
                    'keys' => $keys,
                    'at' => now()->toIso8601String(),
                ]));
            }
        } catch (\Throwable) {
            $this->metrics->redisFallback();
        }
    }

    private function tagKey(string $tag, string $key, int $ttl): void
    {
        $indexKey = config('rush_cache.namespaces.tags').':'.$tag;
        try {
            $keys = $this->store()->get($indexKey, []);
            if (! is_array($keys)) {
                $keys = [];
            }
            $keys[$key] = true;
            $this->store()->put($indexKey, $keys, max($ttl, 3600));
        } catch (\Throwable) {
            $this->metrics->redisFallback();
        }
    }
}
