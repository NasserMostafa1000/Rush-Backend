<?php

namespace App\Business\Cache;

use Illuminate\Support\Facades\DB;

/**
 * Transactional outbox for cache invalidation that must not be lost mid-TX.
 */
class CacheInvalidationOutbox
{
    /**
     * @param  list<string>  $keys
     * @param  list<string>  $tags
     */
    public static function queue(array $keys, array $tags): void
    {
        DB::table('cache_invalidation_outbox')->insert([
            'payload' => json_encode(['keys' => $keys, 'tags' => $tags], JSON_THROW_ON_ERROR),
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function drain(CacheManager $cache, int $limit = 100): int
    {
        $rows = DB::table('cache_invalidation_outbox')
            ->whereNull('processed_at')
            ->where('available_at', '<=', now())
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $n = 0;
        foreach ($rows as $row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $keys = $payload['keys'] ?? [];
            $tags = $payload['tags'] ?? [];
            $cache->invalidate(
                is_array($keys) ? $keys : [],
                is_array($tags) ? $tags : [],
                useOutbox: false,
            );
            DB::table('cache_invalidation_outbox')
                ->where('id', $row->id)
                ->update(['processed_at' => now(), 'updated_at' => now()]);
            $n++;
        }

        return $n;
    }
}
