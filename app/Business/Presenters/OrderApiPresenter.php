<?php

namespace App\Business\Presenters;

use App\Business\Services\CloudflareR2Service;
use App\Business\Services\PaymentService;
use App\Business\Support\DriverQueue;
use App\Business\Support\OrderRoute;
use App\Business\Support\TripRules;
use App\Data\Models\DriverVehicle;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderStatus;
use App\Data\Models\OrderStatusEvent;
use Illuminate\Support\Facades\Cache;

/**
 * Frozen Flutter/mobile JSON shape for orders.
 *
 * Reuse this presenter from any service/admin exporter — do not rename keys,
 * change money string types, or alter nesting without a coordinated app release.
 */
class OrderApiPresenter
{
    /** Eager-load graph required by {@see present()} (list + detail). */
    public const RELATIONS = [
        'service',
        'status',
        'promoCode',
        'driver.driverProfile',
        'driver.driverVehicles.transportation',
        'details.transportation',
        'details.deliveryPreference',
        'details.deliverySpeed',
        'statusEvents.status',
        'payments',
    ];

    public function __construct(
        private readonly CloudflareR2Service $r2,
        private readonly PaymentService $payments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Order $order): array
    {
        if (! $order->relationLoaded('driver')) {
            $order->loadMissing('driver');
        }

        return [
            'id' => $order->id,
            'service_id' => (int) $order->service_id,
            'service_name' => $order->service?->service_name,
            'status_id' => (int) $order->status_id,
            'status' => OrderStatus::codeFromId((int) $order->status_id),
            'payment_method' => $order->payment_method,
            'payer' => $order->payer,
            'pickup_timing' => $order->pickup_timing,
            'scheduled_pickup_at' => $order->scheduled_pickup_at?->utc()->toIso8601String(),
            'distance_km' => $order->distance_km !== null ? (string) $order->distance_km : null,
            'subtotal' => (string) $order->subtotal,
            'discount_amount' => (string) $order->discount_amount,
            'tip_amount' => (string) $order->tip_amount,
            'driver_earning_amount' => $order->driver_earning_amount !== null
                ? (string) $order->driver_earning_amount
                : null,
            'loyalty_discount_amount' => (string) $order->loyalty_discount_amount,
            'loyalty_points_redeemed' => (int) $order->loyalty_points_redeemed,
            'promo_code' => $order->promoCode?->code,
            'total' => (string) $order->total,
            'per_km_rate' => $order->per_km_rate !== null ? (string) $order->per_km_rate : null,
            'distance_fee' => $order->distance_fee !== null ? (string) $order->distance_fee : null,
            'vehicle_fee' => $order->vehicle_fee !== null ? (string) $order->vehicle_fee : null,
            'app_commission' => $order->app_commission !== null ? (string) $order->app_commission : null,
            'rush_fee' => (string) ($order->rush_fee ?? 0),
            // What the driver will net if this order is delivered: total paid by the
            // customer − tip − app commission − rush fee (tip is paid on top).
            'expected_driver_earning' => (string) max(0.0, round((float) $order->total - (float) ($order->tip_amount ?? 0) - (float) ($order->app_commission ?? \App\Business\Support\TripRules::appCommission()) - (float) ($order->rush_fee ?? 0), 2)),
            'location_change_fee' => $order->location_change_fee !== null ? (string) $order->location_change_fee : null,
            'location_change_km' => $order->location_change_km !== null ? (string) $order->location_change_km : null,
            'return_distance_km' => $order->return_distance_km !== null ? (string) $order->return_distance_km : null,
            'return_distance_fee' => $order->return_distance_fee !== null ? (string) $order->return_distance_fee : null,
            'cancellation_fee_total' => $order->cancellation_fee_total !== null ? (string) $order->cancellation_fee_total : null,
            'pricing_breakdown' => $order->pricing_breakdown,
            'offer_search_radius_m' => $order->offer_search_radius_m !== null ? (int) $order->offer_search_radius_m : null,
            'estimated_pickup_minutes' => $order->estimated_pickup_minutes,
            'estimated_delivery_minutes' => $order->estimated_delivery_minutes,
            'rating' => $order->rating,
            'rating_comment' => $order->rating_comment,
            'delivery_proof_path' => $order->delivery_proof_path,
            'delivery_proof_url' => $this->r2->url($order->delivery_proof_path),
            'picked_up_at' => $order->picked_up_at?->utc()->toIso8601String(),
            'dropoff_wait_started_at' => $order->dropoff_wait_started_at?->utc()->toIso8601String(),
            'delivered_at' => $order->delivered_at?->utc()->toIso8601String(),
            'dropoff_wait_minutes' => TripRules::dropoffWaitMinutes(),
            'can_driver_cancel' => $this->canDriverCancel($order),
            'can_change_dropoff' => $this->canChangeDropoff($order),
            'delivered_at' => $order->delivered_at?->utc()->toIso8601String(),
            'can_cancel' => OrderStatus::isCancellable((int) $order->status_id),
            'cancellation_reason' => $order->cancellation_reason,
            'cancelled_by' => $order->cancelled_by,
            'cancelled_at' => $order->cancelled_at?->utc()->toIso8601String(),
            'refund_status' => $order->refund_status,
            'driver_id' => $order->driver?->public_id,
            'driver' => $this->presentDriverSummary($order),
            'is_rush' => DriverQueue::isRush($order),
            'queue_position' => $order->queue_position,
            // Before a driver accepts, or while waiting in a driver's queue.
            'can_cancel' => OrderStatus::isCancellable((int) $order->status_id)
                || ((int) $order->status_id === OrderStatus::DRIVER_ASSIGNED
                    && $order->driver_id !== null
                    && ! \App\Business\Support\DriverQueue::isCurrent($order)),
            // Non-null while the order waits behind others in the driver's queue.
            'queue' => DriverQueue::infoFor($order),
            'receipt' => [
                'order_id' => $order->id,
                'transaction_id' => $order->relationLoaded('payments')
                    ? optional($order->payments->sortByDesc('id')->first())->transaction_id
                    : null,
                'payment_method' => $order->payment_method,
                'total' => (string) $order->total,
                'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
                'paid_at' => $order->relationLoaded('payments')
                    ? optional($order->payments->sortByDesc('id')->first())->paid_at?->utc()->toIso8601String()
                    : null,
            ],
            'offer_expires_at' => $order->offer_expires_at?->utc()->toIso8601String(),
            'ordered_at' => $order->ordered_at?->utc()->toIso8601String(),
            'created_at' => $order->created_at?->utc()->toIso8601String(),
            'timeline' => $order->relationLoaded('statusEvents')
                ? $order->statusEvents->map(fn (OrderStatusEvent $e) => [
                    'status' => OrderStatus::codeFromId((int) $e->status_id),
                    'note' => $e->note,
                    'occurred_at' => $e->occurred_at?->utc()->toIso8601String(),
                ])->values()->all()
                : [],
            'payment' => $order->relationLoaded('payments')
                ? optional($order->payments->sortByDesc('id')->first(), fn ($p) => $this->payments->presentPayment($p))
                : null,
            'stops' => OrderRoute::stops($order),
            'next_stop' => OrderRoute::next($order),
            'details' => $order->details->map(function (OrderDetail $d) {
                return [
                    'id' => $d->id,
                    'transportation_id' => (int) $d->transportation_id,
                    'transportation' => $d->transportation?->code,
                    'delivery_preference_id' => $d->delivery_preference_id !== null ? (int) $d->delivery_preference_id : null,
                    'delivery_preference' => $d->deliveryPreference?->code,
                    'delivery_speed_id' => (int) $d->delivery_speed_id,
                    'delivery_speed' => $d->deliverySpeed?->code,
                    'minutes' => $d->minutes,
                    'pickup_latitude' => (string) $d->pickup_latitude,
                    'pickup_longitude' => (string) $d->pickup_longitude,
                    'dropoff_latitude' => (string) $d->dropoff_latitude,
                    'dropoff_longitude' => (string) $d->dropoff_longitude,
                    'pickup_address' => $d->pickup_address,
                    'pickup_building_name' => $d->pickup_building_name,
                    'pickup_apartment_number' => $d->pickup_apartment_number,
                    'pickup_place_type' => $d->pickup_place_type,
                    'dropoff_address' => $d->dropoff_address,
                    'dropoff_building_name' => $d->dropoff_building_name,
                    'dropoff_apartment_number' => $d->dropoff_apartment_number,
                    'dropoff_place_type' => $d->dropoff_place_type,
                    'package_size' => $d->package_size,
                    'pickup_notes' => $d->pickup_notes,
                    'dropoff_notes' => $d->dropoff_notes,
                    'store_name' => $d->store_name,
                    'shopping_request' => $d->shopping_request,
                    'is_already_paid' => $d->is_already_paid,
                    'expected_order_value' => $d->expected_order_value !== null ? (string) $d->expected_order_value : null,
                    'invoice_image_path' => $d->invoice_image_path,
                    'invoice_image_url' => $this->r2->url($d->invoice_image_path),
                    'sender_name' => $d->sender_name,
                    'sender_phone' => $d->sender_phone,
                    'receiver_name' => $d->receiver_name,
                    'receiver_phone' => $d->receiver_phone,
                    'inside_the_package' => $d->inside_the_package,
                    'collect_payment' => (bool) $d->collect_payment,
                    'collect_amount' => $d->collect_amount !== null ? (string) $d->collect_amount : null,
                    'picked_up_at' => $d->picked_up_at?->utc()->toIso8601String(),
                    'pickup_arrived_at' => $d->pickup_arrived_at?->utc()->toIso8601String(),
                    'dropoff_arrived_at' => $d->dropoff_arrived_at?->utc()->toIso8601String(),
                    'delivered_at' => $d->delivered_at?->utc()->toIso8601String(),
                    'delivery_proof_url' => $this->r2->url($d->delivery_proof_path),
                ];
            })->values()->all(),
        ];
    }

    private function canDriverCancel(Order $order): bool
    {
        if ((int) $order->status_id !== OrderStatus::PICKED_UP) {
            return false;
        }
        if ($order->dropoff_wait_started_at === null) {
            return false;
        }

        return $order->dropoff_wait_started_at
            ->copy()
            ->addMinutes(TripRules::dropoffWaitMinutes())
            ->lte(now('UTC'));
    }

    private function canChangeDropoff(Order $order): bool
    {
        if ((int) $order->status_id !== OrderStatus::PICKED_UP) {
            return false;
        }

        return $order->details->contains(
            fn (OrderDetail $d) => $d->dropoff_arrived_at !== null && $d->delivered_at === null
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presentDriverSummary(Order $order): ?array
    {
        $driver = $order->driver;
        if (! $driver) {
            return null;
        }

        if (! $order->relationLoaded('driver') || ($driver->relationLoaded('driverProfile') === false)) {
            $driver->loadMissing(['driverProfile', 'driverVehicles.transportation']);
        }

        $profile = $driver->driverProfile;
        $vehicle = $driver->driverVehicles
            ? $driver->driverVehicles->firstWhere('is_current', true)
            : null;

        if ($vehicle === null) {
            $vehicle = DriverVehicle::query()
                ->with('transportation')
                ->where('user_id', $driver->id)
                ->where('is_current', true)
                ->first();
        } elseif (! $vehicle->relationLoaded('transportation')) {
            $vehicle->loadMissing('transportation');
        }

        $rating = $this->ratingOf((int) $driver->id);

        return [
            'id' => $driver->public_id,
            'name' => $driver->name,
            'phone' => $driver->phone,
            'rating' => $rating['average'],
            'ratings_count' => $rating['count'],
            'profile_image_url' => $this->r2->url($profile?->personal_photo_path ?: $driver->profile_image_path),
            'vehicle' => $vehicle ? [
                'transportation' => $vehicle->transportation?->code,
                'model' => $vehicle->model,
                'color' => $vehicle->color,
                'plate_number' => $vehicle->plate_number,
            ] : null,
        ];
    }

    /**
     * Average of the stars customers gave this driver; null until the first one.
     *
     * @return array{average: float|null, count: int}
     */
    private function ratingOf(int $driverId): array
    {
        // Polled on every tracking refresh; the aggregate only changes when an
        // order rating changes, and Order::booted() forgets this key then.
        return Cache::remember(
            Order::driverRatingCacheKey($driverId),
            now()->addMinutes(10),
            fn () => $this->computeRatingOf($driverId),
        );
    }

    /** @return array{average: float|null, count: int} */
    private function computeRatingOf(int $driverId): array
    {
        $row = Order::query()->where('driver_id', $driverId)->whereNotNull('rating')
            ->selectRaw('AVG(rating) as average, COUNT(*) as total')->first();
        $count = (int) ($row?->total ?? 0);

        return [
            'average' => $count > 0 ? round((float) $row->average, 1) : null,
            'count' => $count,
        ];
    }
}
