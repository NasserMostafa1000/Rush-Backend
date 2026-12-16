<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Events\DriverLocationUpdated;
use Illuminate\Support\Facades\Cache;

class LocationService
{
    public function __construct(private readonly H3Service $h3)
    {
    }

    /**
     * Persist GPS on users (+ sync driver_profiles when driver) and compute H3 index.
     *
     * @return array{latitude: string, longitude: string, h3_index: string, location_updated_at: string|null}
     */
    public function update(User $user, float $latitude, float $longitude): array
    {
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            throw ApiException::make('location_invalid', 'latitude/longitude out of range.', 422);
        }

        $h3Index = $this->h3->index($latitude, $longitude);
        if ($h3Index === null) {
            throw ApiException::make('location_invalid', 'Could not compute H3 index for this location.', 422);
        }

        // Drivers ping every second for a smooth map. Persist only every
        // few seconds or after real movement; the live map still gets each ping.
        if ($user->isDriver() && $this->recentlySaved($user, $latitude, $longitude)) {
            $this->broadcastThrottledLocation($user, $latitude, $longitude);

            return $this->present($user);
        }

        $user->forceFill([
            'latitude' => $latitude,
            'longitude' => $longitude,
            'h3_index' => $h3Index,
            'location_updated_at' => now(),
        ])->save();

        if ($user->isDriver()) {
            // One UPDATE on the hot path; INSERT only the first time (was SELECT + UPDATE).
            $touched = DriverProfile::query()->where('user_id', $user->id)->update([
                'last_latitude' => $latitude,
                'last_longitude' => $longitude,
            ]);
            if ($touched === 0) {
                DriverProfile::query()->updateOrCreate(
                    ['user_id' => $user->id],
                    ['last_latitude' => $latitude, 'last_longitude' => $longitude],
                );
            }

            // Broadcast only for active trips, throttled to protect the server
            // when thousands of captains report GPS concurrently.
            $this->broadcastThrottledLocation($user, $latitude, $longitude);
        }

        // The model already holds the saved values (decimal:7 casts give the same
        // strings a re-read would), so skip the extra SELECT per GPS ping.
        return $this->present($user);
    }

    public const PERSIST_EVERY_SECONDS = 10;

    public const PERSIST_MOVE_METERS = 30;

    private function recentlySaved(User $user, float $lat, float $lng): bool
    {
        if ($user->location_updated_at === null || $user->latitude === null || $user->longitude === null) {
            return false;
        }
        if ($user->location_updated_at->lt(now()->subSeconds(self::PERSIST_EVERY_SECONDS))) {
            return false;
        }

        return $this->h3->distanceMeters((float) $user->latitude, (float) $user->longitude, $lat, $lng) < self::PERSIST_MOVE_METERS;
    }

    /**
     * @return array{latitude: string|null, longitude: string|null, h3_index: string|null, location_updated_at: string|null}
     */
    public function present(User $user): array
    {
        return [
            'latitude' => $user->latitude !== null ? (string) $user->latitude : null,
            'longitude' => $user->longitude !== null ? (string) $user->longitude : null,
            'h3_index' => $user->h3_index,
            'location_updated_at' => optional($user->location_updated_at)?->toIso8601String(),
        ];
    }

    /**
     * Fan out GPS only to customers of THIS driver's active trips, at most
     * once every few seconds — keeps websockets healthy under heavy load.
     */
    private function broadcastThrottledLocation(User $user, float $latitude, float $longitude): void
    {
        $throttleKey = 'rush:driver-loc-broadcast:'.$user->id;
        if (! Cache::add($throttleKey, 1, now()->addSeconds(4))) {
            return;
        }

        // Only the current order is tracked live; queued customers wait.
        $current = Order::query()
            ->where('driver_id', $user->id)
            ->whereIn('status_id', [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP])
            ->orderByRaw('coalesce(queue_position, 0)')
            ->orderBy('ordered_at')
            ->first(['id', 'user_id', 'driver_id', 'status_id']);

        if ($current) {
            event(new DriverLocationUpdated($current, $user, $latitude, $longitude));
        }
    }
}
