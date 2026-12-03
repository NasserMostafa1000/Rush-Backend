<?php

namespace App\Business\Cache;

/**
 * Domain helpers on top of {@see CacheManager} (L1 → L2 → L3).
 *
 * Smart updates patch a single list item / order entry instead of flushing
 * entire catalogs or every user's order lists.
 */
class SmartCache
{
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

    public function notificationsKey(int $userId): string
    {
        return "rush:notifications:user:{$userId}";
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
        $this->invalidate([$this->notificationsKey($userId)]);
    }

    public function userOrdersListKey(
        int $userId,
        ?string $scope,
        string $search,
        int $page,
        int $perPage,
    ): string {
        $scopeKey = $scope ?: 'all';
        $searchKey = $search === '' ? '-' : md5(mb_strtolower($search));

        return "rush:orders:user:{$userId}:{$scopeKey}:{$searchKey}:p{$page}:n{$perPage}";
    }

    public function putOrder(array $presented): void
    {
        $id = (string) ($presented['id'] ?? '');
        if ($id === '') {
            return;
        }
        $this->put($this->orderKey($id), $presented);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOrder(string $orderId): ?array
    {
        $value = $this->get($this->orderKey($orderId));

        return is_array($value) ? $value : null;
    }

    /**
     * New order: cache the order + prepend into warm first-page lists only.
     *
     * @param  array<string, mixed>  $presented
     */
    public function onOrderCreated(int $userId, array $presented): void
    {
        $this->putOrder($presented);

        foreach (['all', 'active'] as $scope) {
            $this->smartPrependToUserList($userId, $scope, $presented);
        }
    }

    /**
     * Status / detail change: update the single order entry and patch warm lists.
     *
     * @param  array<string, mixed>  $presented
     */
    public function onOrderUpdated(int $userId, array $presented, ?int $driverUserId = null): void
    {
        $this->putOrder($presented);

        $status = (string) ($presented['status'] ?? '');
        $isActive = $this->isActiveStatusCode($status);
        $isHistory = in_array($status, ['delivered', 'cancelled'], true);

        foreach (['all', 'active', 'history'] as $scope) {
            $this->smartPatchUserList($userId, $scope, $presented, $isActive, $isHistory);
        }

        // Driver-facing warm lists (if any) — bump by forgetting first-page keys only.
        if ($driverUserId) {
            foreach (['all', 'active', 'history'] as $scope) {
                $this->forget($this->userOrdersListKey($driverUserId, $scope, '', 1, 20));
                $this->forget($this->userOrdersListKey($driverUserId, $scope, '', 1, 50));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $presented
     */
    private function smartPrependToUserList(int $userId, string $scope, array $presented): void
    {
        foreach ([20, 50] as $perPage) {
            $key = $this->userOrdersListKey($userId, $scope === 'all' ? null : $scope, '', 1, $perPage);
            $cached = $this->get($key);
            if (! is_array($cached) || ! isset($cached['orders']) || ! is_array($cached['orders'])) {
                continue;
            }

            $orders = $cached['orders'];
            $already = false;
            foreach ($orders as $row) {
                if (is_array($row) && ($row['id'] ?? null) === ($presented['id'] ?? null)) {
                    $already = true;
                    break;
                }
            }
            $orders = array_values(array_filter(
                $orders,
                fn ($row) => ! is_array($row) || ($row['id'] ?? null) !== ($presented['id'] ?? null),
            ));
            array_unshift($orders, $presented);
            $cached['orders'] = array_slice($orders, 0, $perPage);
            if (! $already && isset($cached['meta']) && is_array($cached['meta'])) {
                $cached['meta']['total'] = (int) ($cached['meta']['total'] ?? 0) + 1;
                $cached['meta']['has_more'] = ((int) $cached['meta']['page'] * (int) $cached['meta']['per_page'])
                    < (int) $cached['meta']['total'];
            }
            $this->put($key, $cached);
        }
    }

    /**
     * @param  array<string, mixed>  $presented
     */
    private function smartPatchUserList(
        int $userId,
        string $scope,
        array $presented,
        bool $isActive,
        bool $isHistory,
    ): void {
        foreach ([20, 50] as $perPage) {
            $key = $this->userOrdersListKey($userId, $scope === 'all' ? null : $scope, '', 1, $perPage);
            $cached = $this->get($key);
            if (! is_array($cached) || ! isset($cached['orders']) || ! is_array($cached['orders'])) {
                continue;
            }

            $id = $presented['id'] ?? null;
            $orders = $cached['orders'];
            $exists = false;
            foreach ($orders as $i => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $id) {
                    $exists = true;
                    if (
                        ($scope === 'active' && ! $isActive)
                        || ($scope === 'history' && ! $isHistory)
                    ) {
                        unset($orders[$i]);
                    } else {
                        $orders[$i] = $presented;
                    }
                    break;
                }
            }

            if (! $exists) {
                if ($scope === 'active' && $isActive) {
                    array_unshift($orders, $presented);
                } elseif ($scope === 'history' && $isHistory) {
                    array_unshift($orders, $presented);
                } elseif ($scope === 'all') {
                    array_unshift($orders, $presented);
                }
            }

            $orders = array_values($orders);
            $cached['orders'] = array_slice($orders, 0, $perPage);
            $this->put($key, $cached);
        }
    }

    private function isActiveStatusCode(string $status): bool
    {
        return in_array($status, [
            'pending_payment',
            'confirmed',
            'awaiting_cash',
            'awaiting_driver',
            'driver_assigned',
            'picked_up',
        ], true);
    }

    /** @internal testing */
    public static function flushMemory(): void
    {
        L1Store::flushMemory();
    }
}
