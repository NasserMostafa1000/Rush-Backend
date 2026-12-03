<?php

namespace App\Business\Services\Concerns;

use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\Order;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Jobs\SendAdminBroadcastNotificationJob;

/**
 * Admin broadcasts and new-order fanout to drivers.
 */
trait BroadcastsNotifications
{
    /**
     * Queue an admin broadcast. Returns immediately with audience size.
     *
     * @param  array{
     *   title_en: string,
     *   title_ar: string,
     *   body_en: string,
     *   body_ar: string,
     *   route?: string|null,
     *   audience: string
     * }  $payload
     * @return array{queued: true, recipients: int, audience: string}
     */
    public function queueAdminBroadcast(array $payload): array
    {
        $recipients = $this->countBroadcastAudience((string) ($payload['audience'] ?? 'all'));

        // Run in-process after the admin response so delivery does not depend
        // on an external queue worker (still safe if one is also running).
        app()->terminating(function () use ($payload): void {
            try {
                (new SendAdminBroadcastNotificationJob($payload))
                    ->handle(app(self::class));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('Admin broadcast failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        });

        return [
            'queued' => true,
            'recipients' => $recipients,
            'audience' => (string) ($payload['audience'] ?? 'all'),
        ];
    }

    public function countBroadcastAudience(string $audience): int
    {
        $query = User::query()
            ->where('user_role_id', '!=', UserRole::ADMIN)
            ->where('push_notifications_enabled', true);

        $roleId = match ($audience) {
            'customers' => UserRole::PERSONAL,
            'stores' => UserRole::STORE,
            'drivers' => UserRole::DRIVER,
            default => null,
        };
        if ($roleId !== null) {
            $query->where('user_role_id', $roleId);
        } elseif ($audience === 'customers_and_stores') {
            $query->whereIn('user_role_id', [UserRole::PERSONAL, UserRole::STORE]);
        }

        return (int) $query->count();
    }

    /**
     * Notify nearby Active drivers of a new order offer (Figma Captain "Active" toggle).
     *
     * Filters (all required):
     * - role = driver
     * - push_notifications_enabled
     * - H3 disk around every pickup (multi-store)
     * - verification_status = approved
     * - is_online = true  ← inactive/offline drivers NEVER get offers
     * - not carrying another order
     * - current vehicle matches order transportation
     */
    public function notifyApprovedDriversNewOrder(Order $order): int
    {
        $order->loadMissing(['details.transportation', 'service']);
        if ($order->details->isEmpty()) {
            return 0;
        }

        $transportationIds = $order->details
            ->pluck('transportation_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($transportationIds === []) {
            return 0;
        }

        // Union of H3 cells around every pickup (multi-store / multi-leg).
        $cells = [];
        $anchorLat = null;
        $anchorLng = null;
        foreach ($order->details as $detail) {
            $lat = (float) $detail->pickup_latitude;
            $lng = (float) $detail->pickup_longitude;
            if ($anchorLat === null) {
                $anchorLat = $lat;
                $anchorLng = $lng;
            }
            foreach ($this->h3->disk($lat, $lng) as $cell) {
                $cells[$cell] = true;
            }
        }
        $cellList = array_keys($cells);
        if ($cellList === [] || $anchorLat === null) {
            return 0;
        }

        $serviceCode = $order->service?->service_name;

        $drivers = User::query()
            ->where('user_role_id', UserRole::DRIVER)
            ->where('push_notifications_enabled', true)
            ->whereIn('h3_index', $cellList)
            ->whereNotNull('h3_index')
            ->whereHas('driverProfile', function ($q) {
                // Design: only Active (online) approved captains receive nearby offers.
                $q->where('verification_status', DriverProfile::STATUS_APPROVED)
                    ->where('is_online', true);
            })
            ->whereDoesntHave('activeDriverOrders')
            ->whereHas('driverVehicles', function ($q) use ($transportationIds) {
                $q->where('is_current', true)
                    ->whereIn('service_transportation_id', $transportationIds);
            })
            ->get();

        $drivers = $drivers->sortBy(function (User $driver) use ($anchorLat, $anchorLng) {
            return $this->h3->distanceMeters(
                $anchorLat,
                $anchorLng,
                (float) $driver->latitude,
                (float) $driver->longitude,
            );
        })->values();

        $count = 0;
        foreach ($drivers as $driver) {
            $meters = $this->h3->distanceMeters(
                $anchorLat,
                $anchorLng,
                (float) $driver->latitude,
                (float) $driver->longitude,
            );

            $vehicle = DriverVehicle::query()
                ->where('user_id', $driver->id)
                ->where('is_current', true)
                ->first();

            $offerData = [
                'type' => 'new_order_offer',
                'order_id' => $order->id,
                'status' => 'awaiting_driver',
                'service' => $serviceCode,
                'details_count' => $order->details->count(),
                'transportation_ids' => $transportationIds,
                'transportation' => $vehicle?->transportation?->code,
                'distance_meters' => (int) round($meters),
                'h3_index' => $driver->h3_index,
            ];

            $this->push($driver, [
                'title_en' => 'New delivery request nearby',
                'title_ar' => 'طلب توصيل قريب منك',
                'body_en' => "New order {$order->id} is about ".round($meters).'m away.',
                'body_ar' => "طلب جديد {$order->id} على بعد حوالي ".round($meters).' متر.',
                'route' => '/driver/orders/'.$order->id,
                'data' => $offerData,
            ]);

            try {
                event(new \App\Events\DriverOrderOfferCreated($driver, $order, $offerData));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Driver offer broadcast failed', [
                    'order_id' => $order->id,
                    'driver_id' => $driver->id,
                    'error' => $e->getMessage(),
                ]);
            }
            $count++;
        }

        return $count;
    }
}
