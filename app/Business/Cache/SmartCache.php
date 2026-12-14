<?php

namespace App\Business\Cache;

use App\Business\Cache\Concerns\CachesOrderLists;

/**
 * Domain helpers on top of {@see CacheManager} (L1 → L2 → L3).
 *
 * Smart updates patch a single list item / order entry instead of flushing
 * entire catalogs or every user's order lists.
 */
class SmartCache
{
    use CachesOrderLists;

    public const CATALOG_SERVICES = 'rush:catalog:services';
    public const CATALOG_PREFERENCES = 'rush:catalog:delivery_preferences';
    public const CATALOG_SPEEDS = 'rush:catalog:delivery_speeds';
    public const CATALOG_TRANSPORTATIONS = 'rush:catalog:transportations';
    public const CATALOG_LOYALTY = 'rush:catalog:loyalty';

    public function __construct(
        private readonly CacheManager $manager,
        private readonly ?int $defaultTtl = null,
    ) {
    }

    public function manager(): CacheManager
    {
        return $this->manager;
    }

    public function ttl(): int
    {
        return $this->defaultTtl ?? $this->manager->ttlFor('catalog');
    }

    public function enabled(): bool
    {
        return $this->manager->enabled();
    }

    public function remember(string $key, callable $callback, ?int $ttl = null): mixed
    {
        return $this->manager->remember(
            $key,
            $callback,
            $ttl ?? $this->ttlForKey($key),
            $this->tagForKey($key),
        );
    }

    public function get(string $key): mixed
    {
        return $this->manager->get($key, $this->tagForKey($key));
    }

    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        $this->manager->set(
            $key,
            $value,
            $ttl ?? $this->ttlForKey($key),
            $this->tagForKey($key),
        );
    }

    private function tagForKey(string $key): string
    {
        if (str_starts_with($key, 'rush:catalog:') || str_starts_with($key, 'rush:app:')) {
            return 'catalog';
        }
        if (str_starts_with($key, 'rush:order') || str_starts_with($key, 'rush:orders:')) {
            return 'order_snapshot';
        }

        return 'default';
    }

    private function ttlForKey(string $key): int
    {
        return match ($this->tagForKey($key)) {
            'catalog' => $this->manager->ttlFor('catalog'),
            'order_snapshot' => $this->manager->ttlFor('order_snapshot'),
            default => $this->ttl(),
        };
    }

    public function forget(string $key): void
    {
        $this->manager->forget($key);
    }

    public function forgetMany(array $keys): void
    {
        $this->manager->forgetMany($keys);
    }

    public function flushByTag(string $tag): void
    {
        $this->manager->flushByTag($tag);
    }

    public function invalidate(array $keys = [], array $tags = []): void
    {
        $this->manager->invalidate($keys, $tags);
    }

    /**
     * Replace one item in a cached list by id, or prepend if missing.
     *
     * @param  list<array<string, mixed>>|null  $ignored
     */
    public function upsertListItem(
        string $listKey,
        mixed $id,
        array $item,
        string $idField = 'id',
        bool $prependIfMissing = false,
        ?int $ttl = null,
    ): void {
        $list = $this->get($listKey);
        if (! is_array($list)) {
            // Nothing warm — next read rebuilds from DB. Avoid writing a partial list.
            return;
        }

        $found = false;
        foreach ($list as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            if (($row[$idField] ?? null) == $id) {
                $list[$i] = $item;
                $found = true;
                break;
            }
        }

        if (! $found) {
            if ($prependIfMissing) {
                array_unshift($list, $item);
            } else {
                $list[] = $item;
            }
        }

        $this->put($listKey, array_values($list), $ttl);
    }

    public function removeListItem(string $listKey, mixed $id, string $idField = 'id', ?int $ttl = null): void
    {
        $list = $this->get($listKey);
        if (! is_array($list)) {
            return;
        }

        $filtered = array_values(array_filter(
            $list,
            fn ($row) => ! is_array($row) || ($row[$idField] ?? null) != $id,
        ));

        $this->put($listKey, $filtered, $ttl);
    }

    public function orderKey(string $orderId): string
    {
        return 'rush:order:'.strtoupper($orderId);
    }

    public function driverProfileKey(int $userId): string
    {
        return "rush:driver:profile:{$userId}";
    }

    public function driverRatingsKey(int $userId): string
    {
        return "rush:driver:ratings:{$userId}";
    }

    public function notificationsKey(int $userId, ?string $lang = null): string
    {
        return "rush:notifications:user:{$userId}".($lang ? ":{$lang}" : '');
    }

    /**
     * Drop warm driver profile / ratings after identity, vehicle, or new rating.
     */
    public function invalidateDriverProfile(int $userId): void
    {
        $this->invalidate([
            $this->driverProfileKey($userId),
            $this->driverRatingsKey($userId),
        ], ['profile']);
    }

    public function invalidateNotifications(int $userId): void
    {
        $this->invalidate([
            $this->notificationsKey($userId),
            $this->notificationsKey($userId, 'en'),
            $this->notificationsKey($userId, 'ar'),
        ]);
    }

    /** @internal testing */
    public static function flushMemory(): void
    {
        L1Store::flushMemory();
    }
}
