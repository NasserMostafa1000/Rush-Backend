<?php

namespace App\Business\Cache\Concerns;



/**
 * Keeps per-user order lists in sync with order changes.
 */
trait CachesOrderLists
{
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
}
