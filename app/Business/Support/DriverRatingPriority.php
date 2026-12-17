<?php

namespace App\Business\Support;

use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Drivers rated below the admin threshold (by at least one customer) hear about
 * a new order only after a short delay, so better-rated drivers get it first.
 */
final class DriverRatingPriority
{
    public const THRESHOLD_KEY = 'dispatch.low_rating_threshold';

    public const DELAY_KEY = 'dispatch.low_rating_delay_minutes';

    /** Average below this (1–5) counts as low; 0 turns the rule off. */
    public static function threshold(): float
    {
        return AppSetting::floatValue(self::THRESHOLD_KEY, 2.0);
    }

    public static function delayMinutes(): int
    {
        return max(0, AppSetting::intValue(self::DELAY_KEY, 2));
    }

    /** @return list<int> */
    public static function lowRatedIds(): array
    {
        $threshold = self::threshold();
        if ($threshold <= 0) {
            return [];
        }

        return Cache::remember('dispatch:low_rated_ids:'.$threshold, 60, fn () => Order::query()
            ->whereNotNull('driver_id')
            ->whereNotNull('rating')
            ->groupBy('driver_id')
            // Inline the float (safe: cast) so SQLite compares numbers, not text.
            ->havingRaw('AVG(rating) < '.number_format($threshold, 2, '.', ''))
            ->pluck('driver_id')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    public static function isLowRated(int $driverId): bool
    {
        return in_array($driverId, self::lowRatedIds(), true);
    }

    /** True while low-rated drivers must still wait for this order. */
    public static function isHeldBack(Order $order): bool
    {
        $delay = self::delayMinutes();

        return $delay > 0 && $order->offerStartsAt()->copy()->addMinutes($delay)->gt(now('UTC'));
    }

    /** True once per order, when the wait is over and low-rated drivers should be told. */
    public static function releaseDue(Order $order): bool
    {
        if (self::isHeldBack($order) || self::lowRatedIds() === []) {
            return false;
        }

        return Cache::add('dispatch:low_rated_released:'.$order->id, 1, now()->addDay());
    }

    /** @return array{avg: ?float, count: int} */
    public static function summary(int $driverId): array
    {
        $row = DB::table('orders')
            ->where('driver_id', $driverId)
            ->whereNotNull('rating')
            ->selectRaw('AVG(rating) as avg, COUNT(*) as n')
            ->first();

        return [
            'avg' => $row && $row->n ? round((float) $row->avg, 1) : null,
            'count' => (int) ($row->n ?? 0),
        ];
    }
}
