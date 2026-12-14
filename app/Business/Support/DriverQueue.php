<?php

namespace App\Business\Support;

use App\Data\Models\AppSetting;
use App\Data\Models\DeliverySpeed;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Driver order queue.
 *
 * - A Rush order goes only to a driver with no order at all, and while the
 *   driver carries it he gets no other offers.
 * - A Standard order may be queued behind other Standard orders, up to
 *   max() orders in hand. The driver works them one by one, in the order
 *   he accepted them: only the first (current) one is live for tracking.
 */
final class DriverQueue
{
    public const DEFAULT_MAX = 5;

    /** Average city speed used for waiting-time estimates. */
    private const KMH = 30.0;

    /** Handling time per stop (parking, handover, photos). */
    private const STOP_MINUTES = 5;

    private const ACTIVE = [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP];

    public static function max(): int
    {
        return max(1, AppSetting::intValue('order.max_standard_queue', self::DEFAULT_MAX));
    }

    public static function isRush(Order $order): bool
    {
        $order->loadMissing('details');

        return $order->details->contains(
            fn ($d) => (int) $d->delivery_speed_id === DeliverySpeed::RUSH,
        );
    }

    /** The driver's orders in hand, current first. */
    public static function active(int $driverId): Collection
    {
        return Order::query()
            ->with('details')
            ->where('driver_id', $driverId)
            ->whereIn('status_id', self::ACTIVE)
            ->orderByRaw('coalesce(queue_position, 0)')
            ->orderBy('ordered_at')
            ->get();
    }

    public static function current(int $driverId): ?Order
    {
        return self::active($driverId)->first();
    }

    public static function isCurrent(Order $order): bool
    {
        if (! $order->driver_id) {
            return false;
        }

        return self::current((int) $order->driver_id)?->id === $order->id;
    }

    /** Whether the driver may take this order now. */
    public static function canTake(User $driver, Order $order): bool
    {
        $active = self::active((int) $driver->id);
        if ($active->isEmpty()) {
            return true;
        }
        if (self::isRush($order)) {
            return false;
        }

        return self::takesStandard($active);
    }

    /** Whether the driver still gets (Standard) offers at all. */
    public static function acceptsOffers(User $driver): bool
    {
        $active = self::active((int) $driver->id);

        return $active->isEmpty() || self::takesStandard($active);
    }

    /** Whether the driver has nothing in hand (may get Rush offers). */
    public static function isFree(User $driver): bool
    {
        return ! Order::query()
            ->where('driver_id', $driver->id)
            ->whereIn('status_id', self::ACTIVE)
            ->exists();
    }

    private static function takesStandard(Collection $active): bool
    {
        if ($active->contains(fn (Order $o) => self::isRush($o))) {
            return false;
        }

        return $active->count() < self::max();
    }

    /** Next free slot for a newly accepted order. */
    public static function nextPosition(int $driverId): int
    {
        $max = Order::query()
            ->where('driver_id', $driverId)
            ->whereIn('status_id', self::ACTIVE)
            ->max('queue_position');

        return ((int) $max) + 1;
    }

    /**
     * Customer-facing queue state of an assigned order, or null when it is
     * the driver's current order (live tracking) or not assigned.
     *
     * @return array{position:int, ahead:int, total:int, starts_in_minutes:int, starts_at:string}|null
     */
    public static function infoFor(Order $order): ?array
    {
        if (! $order->driver_id || (int) $order->status_id !== OrderStatus::DRIVER_ASSIGNED) {
            return null;
        }

        $driver = $order->relationLoaded('driver') ? $order->driver : User::query()->find($order->driver_id);
        $active = self::active((int) $order->driver_id);
        $index = $active->search(fn (Order $o) => $o->id === $order->id);
        if ($index === false || $index === 0) {
            return null;
        }

        $minutes = 0.0;
        $fromLat = $driver?->latitude !== null ? (float) $driver->latitude : null;
        $fromLng = $driver?->longitude !== null ? (float) $driver->longitude : null;
        foreach ($active->take($index) as $i => $ahead) {
            [$pickLat, $pickLng] = self::firstPickup($ahead);
            $trip = self::tripMinutes($ahead);
            if ($i === 0 && (int) $ahead->status_id === OrderStatus::PICKED_UP) {
                // Already on the way to the drop-off: roughly half the trip left.
                $minutes += $trip * 0.5;
            } else {
                $minutes += self::hopMinutes($fromLat, $fromLng, $pickLat, $pickLng) + $trip;
            }
            [$fromLat, $fromLng] = self::lastDropoff($ahead);
        }

        $minutes = (int) max(1, ceil($minutes));

        return [
            'position' => $index + 1,
            'ahead' => $index,
            'total' => $active->count(),
            'starts_in_minutes' => $minutes,
            'starts_at' => now('UTC')->addMinutes($minutes)->toIso8601String(),
        ];
    }

    /** Minutes from first pickup to last drop-off, stops included. */
    private static function tripMinutes(Order $order): float
    {
        $km = (float) ($order->distance_km ?? 0);
        $stops = max(2, $order->details->count() * 2);

        return $km / self::KMH * 60 + $stops * self::STOP_MINUTES;
    }

    private static function hopMinutes(?float $lat1, ?float $lng1, ?float $lat2, ?float $lng2): float
    {
        if ($lat1 === null || $lng1 === null || $lat2 === null || $lng2 === null) {
            return 10.0;
        }
        // Straight line × 1.3 approximates the road distance.
        $km = self::haversineKm($lat1, $lng1, $lat2, $lng2) * 1.3;

        return $km / self::KMH * 60;
    }

    /** @return array{0: ?float, 1: ?float} */
    private static function firstPickup(Order $order): array
    {
        $d = $order->details->first();

        return [$d?->pickup_latitude !== null ? (float) $d->pickup_latitude : null, $d?->pickup_longitude !== null ? (float) $d->pickup_longitude : null];
    }

    /** @return array{0: ?float, 1: ?float} */
    private static function lastDropoff(Order $order): array
    {
        $d = $order->details->last();

        return [$d?->dropoff_latitude !== null ? (float) $d->dropoff_latitude : null, $d?->dropoff_longitude !== null ? (float) $d->dropoff_longitude : null];
    }

    private static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    /** Builder constraint: drivers that may take this order. */
    public static function eligibleDrivers(Builder $drivers, Order $order): Builder
    {
        if (self::isRush($order)) {
            return $drivers->whereDoesntHave('activeDriverOrders');
        }

        $rush = DeliverySpeed::RUSH;

        return $drivers
            ->whereDoesntHave('activeDriverOrders', fn ($q) => $q->whereHas('details', fn ($d) => $d->where('delivery_speed_id', $rush)))
            ->has('activeDriverOrders', '<', self::max());
    }
}
