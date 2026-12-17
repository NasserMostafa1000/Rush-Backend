<?php

namespace App\Business\Services;

use App\Business\Auth\FirebaseTokenVerifier;
use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use App\Business\Services\Concerns\BuildsDriverEarnings;
use App\Business\Services\Concerns\CompletesTripStops;
use App\Business\Services\Concerns\HandlesDriverTrip;
use App\Business\Support\DriverQueue;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\Order;
use App\Data\Models\OrderDriverDecline;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;

class DriverOrderService
{
    use BuildsDriverEarnings;
    use CompletesTripStops;
    use HandlesDriverTrip;

    public function __construct(
        private readonly DriverService $drivers,
        private readonly OrderService $orders,
        private readonly PaymentService $payments,
        private readonly NotificationService $notifications,
        private readonly CloudflareR2Service $r2,
        private readonly LocationService $locations,
        private readonly H3Service $h3,
        private readonly DriverEarningsSettingsService $driverEarnings,
        private readonly DriverWalletService $wallets,
        private readonly CodSettlementService $cod,
        private readonly SmartCache $cache,
        private readonly FirebaseTokenVerifier $firebase,
    ) {}

    /**
     * @return array{driver: array}
     */
    public function setOnline(User $driver, bool $online, ?float $lat = null, ?float $lng = null): array
    {
        $profile = $this->drivers->ensureProfile($driver);

        if ($online && ! $profile->canGoOnline()) {
            throw ApiException::make(
                'driver_not_verified',
                __('api.driver_not_verified'),
                422,
                ['verification_status' => $profile->verification_status],
            );
        }

        if ($online && ! DriverQueue::acceptsOffers($driver)) {
            throw ApiException::make('driver_busy', __('api.driver_busy'), 409);
        }

        if ($online) {
            $vehicle = DriverVehicle::query()
                ->where('user_id', $driver->id)
                ->where('is_current', true)
                ->first();
            if (! $vehicle) {
                throw ApiException::make('vehicle_required', __('api.vehicle_required'), 422);
            }
        }

        $updates = [
            'is_online' => $online,
            'last_online_at' => now(),
        ];
        if ($lat !== null) {
            $updates['last_latitude'] = $lat;
        }
        if ($lng !== null) {
            $updates['last_longitude'] = $lng;
        }

        $profile->forceFill($updates)->save();
        // present() below is cached: drop the stale online state first.
        $this->cache->invalidateDriverProfile((int) $driver->id);

        // Keep users.h3_index in sync so nearby-order fanout can query by hex.
        if ($lat !== null && $lng !== null) {
            $this->locations->update($driver, $lat, $lng);
        }

        return ['driver' => $this->drivers->present($driver->fresh())];
    }

    /**
     * Nearby/available offers for an online approved driver (H3 disk around driver).
     *
     * @return array{orders: list<array>}
     */
    public function available(User $driver): array
    {
        $profile = $this->assertOnlineApproved($driver);
        // Hidden while on a Rush order or with a full Standard queue.
        if (! DriverQueue::acceptsOffers($driver)) {
            return ['orders' => [], 'is_online' => false];
        }
        $free = DriverQueue::isFree($driver);

        $transportationId = $this->currentTransportationId($driver);

        $query = Order::query()
            ->with([
                'service', 'status', 'details.transportation',
                'details.deliveryPreference', 'details.deliverySpeed',
            ])
            ->where('status_id', OrderStatus::AWAITING_DRIVER)
            ->whereNull('driver_id')
            ->where(fn ($q) => $q->whereNull('scheduled_pickup_at')
                ->orWhere('scheduled_pickup_at', '<=', now('UTC')->addMinutes(Order::SCHEDULED_LEAD_MINUTES)))
            ->orderByDesc('ordered_at')
            ->limit(100);

        if ($transportationId) {
            $query->whereHas('details', fn ($q) => $q->where('transportation_id', $transportationId));
        }

        $declinedIds = OrderDriverDecline::query()
            ->where('user_id', $driver->id)
            ->pluck('order_id')
            ->all();
        if ($declinedIds !== []) {
            $query->whereNotIn('id', $declinedIds);
        }

        // Low-rated drivers see a new order only after the admin delay.
        if (\App\Business\Support\DriverRatingPriority::isLowRated((int) $driver->id)) {
            $delay = \App\Business\Support\DriverRatingPriority::delayMinutes();
            if ($delay > 0) {
                $query->whereRaw('COALESCE(ordered_at, created_at) <= ?', [now('UTC')->subMinutes($delay)]);
            }
        }

        // A driver already holding Standard orders only sees Standard offers.
        if (! $free) {
            $query->whereDoesntHave('details', fn ($q) => $q->where('delivery_speed_id', \App\Data\Models\DeliverySpeed::RUSH));
        }

        $orders = $query->get();

        // Nearby if ANY pickup (multi-store) is within the search radius.
        // Without a GPS fix, skip city-wide leakage — return no offers.
        $driverLat = $driver->latitude !== null ? (float) $driver->latitude : null;
        $driverLng = $driver->longitude !== null ? (float) $driver->longitude : null;
        if ($driverLat === null || $driverLng === null) {
            return [
                'orders' => [],
                'is_online' => (bool) $profile->is_online,
            ];
        }

        $orders = $orders->filter(function (Order $order) use ($driverLat, $driverLng) {
            $radius = max(
                \App\Business\Support\TripRules::DEFAULT_OFFER_RADIUS_M,
                (int) ($order->offer_search_radius_m ?: 0) ?: $this->h3->radiusMeters()
            );
            foreach ($order->details as $detail) {
                $meters = $this->h3->distanceMeters($driverLat, $driverLng, (float) $detail->pickup_latitude, (float) $detail->pickup_longitude);
                if ($meters <= $radius) {
                    return true;
                }
            }

            return false;
        })->values();

        return [
            'orders' => $orders->map(fn (Order $o) => $this->orders->present($o))->values()->all(),
            'is_online' => (bool) $profile->is_online,
        ];
    }

    /**
     * @return array{orders: list<array>}
     */
    public function mine(User $driver, ?string $scope = null): array
    {
        $this->assertDriver($driver);

        $query = Order::query()
            ->with([
                'service', 'status', 'details.transportation',
                'details.deliveryPreference', 'details.deliverySpeed', 'payments',
            ])
            ->where('driver_id', $driver->id)
            ->limit(100);

        $scope = $scope ? strtolower($scope) : null;
        if ($scope === 'active') {
            // Queue order: the current trip first, then the waiting ones.
            $query->whereIn('status_id', [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP])
                ->orderByRaw('coalesce(queue_position, 0)')
                ->orderBy('ordered_at');
        } else {
            $query->orderByDesc('ordered_at');
        }
        if ($scope === 'completed') {
            $query->where('status_id', OrderStatus::DELIVERED);
        } elseif ($scope === 'cancelled') {
            $query->where('status_id', OrderStatus::CANCELLED);
        } elseif ($scope === 'history') {
            $query->whereIn('status_id', [OrderStatus::DELIVERED, OrderStatus::CANCELLED]);
        }

        return [
            'orders' => $query->get()->map(fn (Order $o) => $this->orders->present($o))->values()->all(),
        ];
    }

    /**
     * @return array{order: array}
     */
    public function show(User $driver, string $orderId): array
    {
        $this->assertDriver($driver);
        $order = $this->findVisibleToDriver($driver, $orderId);

        return ['order' => $this->orders->present($order)];
    }

    private function findAssigned(User $driver, string $orderId): Order
    {
        $this->assertDriver($driver);

        $order = Order::query()
            ->with([
                'service', 'status', 'promoCode', 'driver',
                'details.transportation', 'details.deliveryPreference', 'details.deliverySpeed',
                'statusEvents.status', 'payments',
            ])
            ->where('id', strtoupper($orderId))
            ->where('driver_id', $driver->id)
            ->first();

        if (! $order) {
            throw ApiException::make('not_found', 'Order not found for this driver.', 404);
        }

        return $order;
    }

    private function findVisibleToDriver(User $driver, string $orderId): Order
    {
        $order = Order::query()
            ->with([
                'service', 'status', 'promoCode', 'driver',
                'details.transportation', 'details.deliveryPreference', 'details.deliverySpeed',
                'statusEvents.status', 'payments',
            ])
            ->where('id', strtoupper($orderId))
            ->where(function ($q) use ($driver) {
                $q->where('driver_id', $driver->id)
                    ->orWhere(function ($q2) {
                        $q2->where('status_id', OrderStatus::AWAITING_DRIVER)->whereNull('driver_id');
                    });
            })
            ->first();

        if (! $order) {
            throw ApiException::make('not_found', 'Order not found.', 404);
        }

        // Offers must match the driver's current vehicle type.
        if ($order->driver_id === null) {
            $transportationId = $this->currentTransportationId($driver);
            $matches = $transportationId
                && $order->details->contains(fn ($d) => (int) $d->transportation_id === $transportationId);
            if (! $matches) {
                throw ApiException::make(
                    'transportation_mismatch',
                    'Your vehicle type does not match this order.',
                    422,
                );
            }
        }

        return $order;
    }

    private function assertOnlineApproved(User $driver): DriverProfile
    {
        $profile = $this->drivers->ensureProfile($driver);
        if (! $profile->canGoOnline()) {
            throw ApiException::make('driver_not_verified', __('api.driver_not_verified'), 422);
        }
        if (! $profile->is_online) {
            throw ApiException::make('driver_offline', __('api.driver_offline'), 422);
        }

        return $profile;
    }

    private function currentTransportationId(User $driver): ?int
    {
        $vehicle = DriverVehicle::query()
            ->where('user_id', $driver->id)
            ->where('is_current', true)
            ->first();

        return $vehicle ? (int) $vehicle->service_transportation_id : null;
    }

    private function assertDriver(User $user): void
    {
        if ((int) $user->user_role_id !== UserRole::DRIVER) {
            throw ApiException::make('driver_only', 'This action is only available for drivers.', 403);
        }
    }
}
