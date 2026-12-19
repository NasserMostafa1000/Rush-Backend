<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Business\Support\DriverQueue;
use App\Business\Support\OrderRoute;
use App\Business\Support\PhoneNumber;
use App\Business\Support\TripRules;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Pickup and drop-off progress. With a detail id only that stop is completed;
 * without one, every remaining stop of that kind is (older app versions).
 */
trait CompletesTripStops
{
    /** Queued orders wait: the driver works them in the order he took them. */
    private function assertCurrentInQueue(Order $order): void
    {
        if (! DriverQueue::isCurrent($order)) {
            throw ApiException::make('order_queued', __('api.order_queued'), 409);
        }
    }

    /**
     * Geofenced "I've arrived" at pickup or dropoff.
     *
     * @return array{order: array}
     */
    public function markArrived(
        User $driver,
        string $orderId,
        string $stopType,
        float $latitude,
        float $longitude,
        ?string $detailId = null,
    ): array {
        $stopType = strtolower($stopType);
        if (! in_array($stopType, ['pickup', 'dropoff'], true)) {
            throw ApiException::make('stop_type_invalid', 'stop_type must be pickup or dropoff.', 422);
        }

        DB::transaction(function () use ($driver, $orderId, $stopType, $latitude, $longitude, $detailId) {
            $order = $this->lockAssigned($driver, $orderId)->load('details');
            $this->assertCurrentInQueue($order);
            $expectedStatus = $stopType === 'pickup'
                ? OrderStatus::DRIVER_ASSIGNED
                : OrderStatus::PICKED_UP;
            if ((int) $order->status_id !== $expectedStatus) {
                throw ApiException::make('invalid_status', 'Cannot arrive at this stop in the current status.', 422, [
                    'current_status' => OrderStatus::codeFromId((int) $order->status_id),
                ]);
            }

            $stops = $stopType === 'pickup' ? OrderRoute::pickups($order) : OrderRoute::dropoffs($order);
            $target = $this->resolveOpenStop($stops, $detailId);
            $stopLat = (float) $target['latitude'];
            $stopLng = (float) $target['longitude'];
            $meters = $this->h3->distanceMeters($latitude, $longitude, $stopLat, $stopLng);
            $geofence = TripRules::arrivalGeofenceMeters();
            if ($meters > $geofence) {
                throw ApiException::make(
                    'too_far_from_stop',
                    'You must be within '.$geofence.' meters of the stop to mark arrived.',
                    422,
                    [
                        'distance_meters' => round($meters, 1),
                        'max_meters' => $geofence,
                    ],
                );
            }

            $now = now('UTC');
            $ids = $target['detail_ids'];
            if ($stopType === 'pickup') {
                OrderDetail::query()->whereIn('id', $ids)->whereNull('pickup_arrived_at')->update([
                    'pickup_arrived_at' => $now,
                    'pickup_arrived_latitude' => $latitude,
                    'pickup_arrived_longitude' => $longitude,
                ]);
            } else {
                OrderDetail::query()->whereIn('id', $ids)->whereNull('dropoff_arrived_at')->update([
                    'dropoff_arrived_at' => $now,
                    'dropoff_arrived_latitude' => $latitude,
                    'dropoff_arrived_longitude' => $longitude,
                ]);
                if ($order->dropoff_wait_started_at === null) {
                    $order->forceFill(['dropoff_wait_started_at' => $now])->save();
                }
            }
        });

        $order = $this->freshTrip($orderId);
        $this->payments->announceOrder($order);

        return ['order' => $this->orders->present($order)];
    }

    /**
     * Driver cancel after dropoff wait — return package fee.
     *
     * @return array{order: array, cancellation_fee: array}
     */
    public function cancelAfterDropoffWait(
        User $driver,
        string $orderId,
        float $latitude,
        float $longitude,
        ?string $reason = null,
    ): array {
        $fee = DB::transaction(function () use ($driver, $orderId, $latitude, $longitude, $reason) {
            $order = $this->lockAssigned($driver, $orderId)->load(['details', 'service', 'details.deliverySpeed']);
            if ((int) $order->status_id !== OrderStatus::PICKED_UP) {
                throw ApiException::make('invalid_status', 'Order must be picked_up to cancel at dropoff.', 422, [
                    'current_status' => OrderStatus::codeFromId((int) $order->status_id),
                ]);
            }

            $openDropoffs = array_values(array_filter(
                OrderRoute::dropoffs($order),
                fn (array $s) => ! $s['done'],
            ));
            if ($openDropoffs === []) {
                throw ApiException::make('invalid_status', 'No open dropoff to cancel.', 422);
            }
            $current = $openDropoffs[0];
            if (! ($current['arrived'] ?? false)) {
                throw ApiException::make('not_arrived', 'Arrive at the dropoff before cancelling.', 422);
            }

            $waitStarted = $order->dropoff_wait_started_at;
            $waitMinutes = TripRules::dropoffWaitMinutes();
            if ($waitStarted === null || $waitStarted->copy()->addMinutes($waitMinutes)->gt(now('UTC'))) {
                throw ApiException::make(
                    'wait_not_elapsed',
                    "Wait {$waitMinutes} minutes after arriving before cancelling.",
                    422,
                    [
                        'wait_minutes' => $waitMinutes,
                        'dropoff_wait_started_at' => $waitStarted?->utc()->toIso8601String(),
                    ],
                );
            }

            $pickup = $order->details->sortBy('position')->first();
            $returnKm = $this->h3->distanceMeters(
                $latitude,
                $longitude,
                (float) $pickup->pickup_latitude,
                (float) $pickup->pickup_longitude,
            ) / 1000.0;
            $perKm = TripRules::returnPerKmRateFor($order);
            $distanceFee = TripRules::returnDistanceFee($returnKm, $perKm);
            $commission = TripRules::appCommission();
            $totalFee = round($distanceFee + $commission, 2);
            $note = trim((string) ($reason ?: 'Recipient unavailable after wait'));

            $breakdown = is_array($order->pricing_breakdown) ? $order->pricing_breakdown : [];
            $breakdown['return_fee'] = [
                'return_distance_km' => round($returnKm, 2),
                'billable_km' => TripRules::billableKmCeil($returnKm),
                'return_per_km_rate' => $perKm,
                'return_distance_fee' => $distanceFee,
                'app_commission' => $commission,
                'cancellation_fee_total' => $totalFee,
            ];

            $cashPatch = [];
            if ($order->payment_method === 'cash') {
                $cashPatch['cash_to_collect'] = $totalFee;
                $cashPatch['cash_settlement_status'] = 'pending';
            }

            $this->payments->transitionOrder($order, OrderStatus::CANCELLED, 'Cancelled by driver: '.$note);
            $order->forceFill(array_merge([
                'cancelled_at' => now('UTC'),
                'cancellation_reason' => $note,
                'cancelled_by' => 'driver',
                'return_distance_km' => round($returnKm, 2),
                'return_per_km_rate' => $perKm,
                'return_distance_fee' => $distanceFee,
                'app_commission' => $order->app_commission ?? $commission,
                'cancellation_fee_total' => $totalFee,
                'driver_earning_amount' => $distanceFee,
                'pricing_breakdown' => $breakdown,
                'refund_status' => $order->payment_method === 'card' ? ($order->refund_status ?? 'none') : $order->refund_status,
            ], $cashPatch))->save();

            return [
                'return_distance_km' => round($returnKm, 2),
                'return_per_km_rate' => $perKm,
                'return_distance_fee' => $distanceFee,
                'app_commission' => $commission,
                'cancellation_fee_total' => $totalFee,
            ];
        });

        $order = $this->freshTrip($orderId);
        $this->wallets->ensureWallet($driver);
        $returnFee = (float) ($fee['return_distance_fee'] ?? 0);
        if ($returnFee > 0) {
            // Credit return distance only (not tip / app commission).
            $this->wallets->creditMisc($driver, $returnFee, 'return_fee', $order->id, 'Return package fee');
        }
        $this->payments->announceOrder($order);

        $customer = User::query()->find($order->user_id);
        if ($customer) {
            $this->notifications->push($customer, [
                'title_en' => 'Delivery cancelled',
                'title_ar' => 'تم إلغاء التوصيل',
                'body_en' => "Order {$order->id} was cancelled after the wait. Return fee: AED {$fee['cancellation_fee_total']}.",
                'body_ar' => "تم إلغاء الطلب {$order->id} بعد الانتظار. رسوم الإرجاع: {$fee['cancellation_fee_total']} درهم.",
                'route' => '/orders/'.$order->id,
                'data' => [
                    'type' => 'order_cancelled_by_driver',
                    'order_id' => $order->id,
                    'cancellation_fee_total' => $fee['cancellation_fee_total'],
                ],
            ]);
        }

        return [
            'order' => $this->orders->present($order),
            'cancellation_fee' => $fee,
        ];
    }

    /**
     * @return array{order: array}
     */
    public function markPickedUp(User $driver, string $orderId, ?string $detailId = null): array
    {
        $this->findAssigned($driver, $orderId);

        $done = DB::transaction(function () use ($driver, $orderId, $detailId) {
            $order = $this->lockAssigned($driver, $orderId)->load('details');
            $this->assertCurrentInQueue($order);
            $stops = $this->stopsToComplete(OrderRoute::pickups($order), $detailId);
            if ($stops === [] && $detailId !== null) {
                return [];
            }
            if ((int) $order->status_id !== OrderStatus::DRIVER_ASSIGNED) {
                throw ApiException::make('invalid_status', 'Order must be driver_assigned to mark picked up.', 422, [
                    'current_status' => OrderStatus::codeFromId((int) $order->status_id),
                ]);
            }

            $this->assertArrived($stops, 'pickup');
            $this->completeStops($stops, ['picked_up_at' => now('UTC')]);
            if ($this->remaining(OrderRoute::pickups($order->load('details'))) === 0) {
                $this->payments->transitionOrder($order, OrderStatus::PICKED_UP, 'Driver picked up the package');
                $order->forceFill(['picked_up_at' => now('UTC')])->save();
            }

            return $stops;
        });

        $order = $this->freshTrip($orderId);
        if ($done !== []) {
            $this->payments->announceOrder($order);
            $this->notifications->notifyPickupDone($order, end($done));
        }

        return ['order' => $this->orders->present($order)];
    }

    /**
     * @return array{order: array}
     */
    public function markDelivered(User $driver, string $orderId, ?UploadedFile $proof = null, ?string $detailId = null, ?string $code = null): array
    {
        $this->assertDeliveryCode($this->findAssigned($driver, $orderId), $detailId, $code);
        $proofPath = $proof ? $this->r2->upload($proof, 'drivers/proofs') : null;

        $done = DB::transaction(function () use ($driver, $orderId, $detailId, $proofPath) {
            $order = $this->lockAssigned($driver, $orderId)->load('details');
            $stops = $this->stopsToComplete(OrderRoute::dropoffs($order), $detailId);
            if ($stops === [] && $detailId !== null) {
                return [];
            }
            if ((int) $order->status_id !== OrderStatus::PICKED_UP) {
                throw ApiException::make('invalid_status', 'Order must be picked_up to mark delivered.', 422, [
                    'current_status' => OrderStatus::codeFromId((int) $order->status_id),
                ]);
            }

            $this->assertArrived($stops, 'dropoff');
            $this->completeStops($stops, array_filter([
                'delivered_at' => now('UTC'),
                'delivery_proof_path' => $proofPath,
            ]));
            if ($this->remaining(OrderRoute::dropoffs($order->load('details'))) === 0) {
                $this->finishOrder($driver, $order, $proofPath);
            }

            return $stops;
        });

        $order = $this->freshTrip($orderId);
        if ($done !== []) {
            $this->payments->announceOrder($order);
            foreach ($done as $stop) {
                $this->notifications->notifyDropoffDone($order, $stop);
            }
        }

        return ['order' => $this->orders->present($order)];
    }

    /** The receiver read out the SMS code sent to their phone: proof the parcel reached them. */
    private function assertDeliveryCode(Order $order, ?string $detailId, ?string $code): void
    {
        if (! config('rush.auth.delivery_code_required')) {
            return;
        }
        if ($detailId === null) {
            throw ApiException::make('app_update_required', 'Update the Rush Driver app to confirm deliveries.', 426);
        }
        if ($code === null || $code === '') {
            throw ApiException::make('delivery_code_required', 'Enter the code sent to the receiver.', 422);
        }

        $stop = collect(OrderRoute::dropoffs($order))
            ->first(fn (array $s) => in_array(strtoupper($detailId), $s['detail_ids'], true));
        if ($stop === null) {
            throw ApiException::make('not_found', 'Stop not found in this order.', 404);
        }

        $demo = config('rush.auth.phone_otp_demo');
        if ($demo && hash_equals((string) $demo, $code)) {
            return;
        }
        try {
            $verified = $this->firebase->verifiedPhone($code);
        } catch (ApiException $e) {
            // A bad code is the receiver's mistake, not the driver's session ending.
            $verified = $e->errorCode === 'otp_invalid' ? '' : throw $e;
        }
        if ($verified === '' || ! hash_equals(PhoneNumber::uae((string) $stop['phone']), $verified)) {
            throw ApiException::make('delivery_code_invalid', 'Wrong delivery code. Ask the receiver again.', 422);
        }
    }

    private function finishOrder(User $driver, Order $order, ?string $proofPath): void
    {
        $this->payments->transitionOrder($order, OrderStatus::DELIVERED, 'Driver delivered the order');
        $order->forceFill(array_filter([
            'delivered_at' => now('UTC'),
            // Snapshot admin-configured earning at delivery time (dashboard rate).
            // Driver net = order total − tip − app commission − rush fee; tip is reported separately.
            'driver_earning_amount' => round((float) $order->total - (float) ($order->tip_amount ?? 0) - (float) ($order->app_commission ?? TripRules::appCommission()) - (float) ($order->rush_fee ?? 0), 2),
            'delivery_proof_path' => $proofPath,
        ], fn ($value) => $value !== null))->save();

        $fresh = $this->freshTrip($order->id);
        $this->wallets->ensureWallet($driver);
        $this->wallets->creditDelivery($driver, $fresh);
        $goods = (float) $fresh->details->sum(fn ($d) => (float) ($d->collect_amount ?? 0));
        $sender = User::query()->find($fresh->user_id);
        if ($goods > 0 && $sender) {
            $this->wallets->settleGoods($driver, $sender, round($goods, 2), $fresh->id);
        }
        $this->cod->markCollectedOnDelivery($fresh);
    }

    private function lockAssigned(User $driver, string $orderId): Order
    {
        return Order::query()
            ->where('id', strtoupper($orderId))
            ->where('driver_id', $driver->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function freshTrip(string $orderId): Order
    {
        return Order::query()->with(OrderApiPresenter::RELATIONS)->findOrFail(strtoupper($orderId));
    }

    /**
     * Stops of one kind this request completes; empty when a retry repeats a finished one.
     *
     * @param  list<array<string, mixed>>  $stops
     * @return list<array<string, mixed>>
     */
    private function stopsToComplete(array $stops, ?string $detailId): array
    {
        $open = array_values(array_filter($stops, fn (array $s) => ! $s['done']));
        if ($detailId === null) {
            return $open;
        }

        foreach ($stops as $stop) {
            if (! in_array(strtoupper($detailId), $stop['detail_ids'], true)) {
                continue;
            }
            if ($stop['done']) {
                return [];
            }
            if ($stop['detail_ids'] !== $open[0]['detail_ids']) {
                throw ApiException::make('invalid_stop', 'Complete the current stop first.', 409);
            }

            return [$stop];
        }

        throw ApiException::make('not_found', 'Stop not found in this order.', 404);
    }

    /**
     * @param  list<array<string, mixed>>  $stops
     * @return array<string, mixed>
     */
    private function resolveOpenStop(array $stops, ?string $detailId): array
    {
        $open = array_values(array_filter($stops, fn (array $s) => ! $s['done']));
        if ($open === []) {
            throw ApiException::make('invalid_stop', 'No open stop of this type.', 422);
        }
        if ($detailId === null) {
            return $open[0];
        }

        foreach ($stops as $stop) {
            if (! in_array(strtoupper($detailId), $stop['detail_ids'], true)) {
                continue;
            }
            if ($stop['done']) {
                throw ApiException::make('already_done', 'This stop is already completed.', 422);
            }
            if ($stop['detail_ids'] !== $open[0]['detail_ids']) {
                throw ApiException::make('invalid_stop', 'Complete the current stop first.', 409);
            }

            return $stop;
        }

        throw ApiException::make('not_found', 'Stop not found in this order.', 404);
    }

    /**
     * @param  list<array<string, mixed>>  $stops
     */
    private function assertArrived(array $stops, string $stopType): void
    {
        foreach ($stops as $stop) {
            if (! ($stop['arrived'] ?? false)) {
                throw ApiException::make(
                    'not_arrived',
                    'Mark arrived at the '.$stopType.' (within geofence) before continuing.',
                    422,
                );
            }
        }
    }

    /** @param  list<array<string, mixed>>  $stops */
    private function completeStops(array $stops, array $values): void
    {
        OrderDetail::query()
            ->whereIn('id', array_merge(...array_column($stops, 'detail_ids')))
            ->update($values);
    }

    /** @param  list<array<string, mixed>>  $stops */
    private function remaining(array $stops): int
    {
        return count(array_filter($stops, fn (array $s) => ! $s['done']));
    }
}
