<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;

/**
 * Customer-facing order queries.
 */
trait ReadsOrders
{
    public function show(User $user, string $orderId): array
    {
        $cached = $this->cache->getOrder($orderId);
        if (is_array($cached)) {
            // Ownership check without full hydrate when possible.
            $owned = Order::query()
                ->where('id', strtoupper($orderId))
                ->where('user_id', $user->id)
                ->exists();
            if ($owned) {
                return ['order' => $this->withLiveQueue($cached)];
            }
        }

        $order = $this->findOwned($user, $orderId);
        $presented = $this->present($order);
        $this->cache->putOrder($presented);

        return ['order' => $presented];
    }

    /** Queue place changes as the driver's other orders end: never serve it from cache. */
    private function withLiveQueue(array $presented): array
    {
        if (($presented['status'] ?? null) !== 'driver_assigned') {
            return $presented;
        }
        $order = Order::query()->with('details')->find($presented['id'] ?? null);
        $presented['queue'] = $order ? \App\Business\Support\DriverQueue::infoFor($order) : null;

        return $presented;
    }

    /**
     * @param  array{scope?: string|null, search?: string|null, page?: int|null, per_page?: int|null}  $filters
     * @return array{orders: list<array>, meta: array}
     */
    public function index(User $user, array $filters = []): array
    {
        $scope = $filters['scope'] ?? null;
        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(50, max(1, (int) ($filters['per_page'] ?? 20)));

        $cacheKey = $this->cache->userOrdersListKey((int) $user->id, $scope, $search, $page, $perPage);
        $cached = $this->cache->get($cacheKey);
        if (is_array($cached) && isset($cached['orders'], $cached['meta'])) {
            $cached['orders'] = array_map(fn ($o) => is_array($o) ? $this->withLiveQueue($o) : $o, $cached['orders']);

            return $cached;
        }

        $query = Order::query()
            ->with(OrderApiPresenter::RELATIONS)
            ->where('user_id', $user->id)
            ->orderByDesc('ordered_at');

        if ($scope === 'active') {
            $query->whereIn('status_id', [
                OrderStatus::PENDING_PAYMENT,
                OrderStatus::CONFIRMED,
                OrderStatus::AWAITING_CASH,
                OrderStatus::AWAITING_DRIVER,
                OrderStatus::DRIVER_ASSIGNED,
                OrderStatus::PICKED_UP,
            ]);
        } elseif ($scope === 'history') {
            $query->whereIn('status_id', [
                OrderStatus::DELIVERED,
                OrderStatus::CANCELLED,
            ]);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(id) LIKE ?', [$like])
                    ->orWhereHas('details', function ($d) use ($like) {
                        $d->whereRaw('LOWER(COALESCE(pickup_address, \'\')) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(dropoff_address, \'\')) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(store_name, \'\')) LIKE ?', [$like]);
                    });
            });
        }

        $total = (clone $query)->count();
        $orders = $query->forPage($page, $perPage)->get();

        $payload = [
            'orders' => $orders->map(function (Order $o) {
                $row = $this->present($o);
                $this->cache->putOrder($row);

                return $row;
            })->values()->all(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => ($page * $perPage) < $total,
            ],
        ];

        // Cache first-page / common list shapes for smart prepend/patch later.
        $this->cache->put($cacheKey, $payload);

        return $payload;
    }

    /**
     * Live-ish tracking payload for the customer (poll-friendly).
     *
     * @return array{tracking: array}
     */
    public function tracking(User $user, string $orderId): array
    {
        $order = $this->findOwned($user, $orderId);
        $order->loadMissing(['driver.driverProfile', 'driver.driverVehicles.transportation', 'status']);

        $status = OrderStatus::codeFromId((int) $order->status_id);
        $presented = $this->present($order);
        $driverPayload = $presented['driver'] ?? null;

        $location = null;
        $queue = $presented['queue'] ?? null;
        // Only while the driver carries this order, never afterwards, and not
        // while it still waits in his queue.
        if ($queue === null && $order->driver && in_array((int) $order->status_id, [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP], true)) {
            $profile = $order->driver->driverProfile;
            $lat = $order->driver->latitude ?? $profile?->last_latitude;
            $lng = $order->driver->longitude ?? $profile?->last_longitude;
            if ($lat !== null && $lng !== null) {
                $location = [
                    'latitude' => (string) $lat,
                    'longitude' => (string) $lng,
                    'updated_at' => ($order->driver->location_updated_at ?? $profile?->last_online_at)?->utc()->toIso8601String(),
                ];
            }
        }

        return [
            'tracking' => [
                'order_id' => $order->id,
                'status' => $status,
                'status_id' => (int) $order->status_id,
                'can_call_driver' => $driverPayload !== null && filled($driverPayload['phone'] ?? null),
                'driver' => $driverPayload,
                'driver_location' => $location,
                'queue' => $queue,
                'stops' => $presented['stops'],
                'next_stop' => $presented['next_stop'],
                'estimated_pickup_minutes' => $order->estimated_pickup_minutes,
                'estimated_delivery_minutes' => $order->estimated_delivery_minutes,
                'picked_up_at' => $order->picked_up_at?->utc()->toIso8601String(),
                'delivered_at' => $order->delivered_at?->utc()->toIso8601String(),
            ],
        ];
    }

    private function findOwned(User $user, string $orderId): Order
    {
        $order = Order::query()
            ->with(OrderApiPresenter::RELATIONS)
            ->where('id', strtoupper($orderId))
            ->where('user_id', $user->id)
            ->first();

        if (! $order) {
            throw ApiException::make('not_found', 'Order not found.', 404);
        }

        return $order;
    }
}
