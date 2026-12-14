<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Business\Support\OrderRoute;
use App\Business\Support\PhoneNumber;
use App\Business\Support\TripRules;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Recipient/customer moves the dropoff after the driver has arrived at delivery.
 */
trait ChangesDropoff
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{order: array, location_change: array}
     */
    public function changeDropoff(User $user, string $orderId, array $payload): array
    {
        $lat = (float) $payload['dropoff_latitude'];
        $lng = (float) $payload['dropoff_longitude'];
        $detailId = isset($payload['detail_id']) ? strtoupper((string) $payload['detail_id']) : null;

        $result = DB::transaction(function () use ($user, $orderId, $payload, $lat, $lng, $detailId) {
            $order = Order::query()
                ->whereKey(strtoupper($orderId))
                ->lockForUpdate()
                ->with(['details', 'service', 'details.deliverySpeed', 'driver'])
                ->firstOrFail();

            $this->assertCanChangeDropoff($user, $order, $detailId);

            $detail = $this->resolveDropoffDetail($order, $detailId);
            $oldLat = (float) $detail->dropoff_latitude;
            $oldLng = (float) $detail->dropoff_longitude;

            // Street distance from the old drop-off to the new one; straight line
            // only if Google Routes is unavailable.
            $extraKm = $this->roads->km($oldLat, $oldLng, $lat, $lng)
                ?? round($this->h3->distanceMeters($oldLat, $oldLng, $lat, $lng) / 1000.0, 2);
            $perKm = TripRules::perKmRateFor($order);
            // Charge distance delta only; original app commission stays on the order.
            $changeFee = round(max(0.0, $extraKm) * $perKm, 2);
            $commissionShown = (float) ($order->app_commission ?? TripRules::appCommission());

            $detail->forceFill([
                'dropoff_latitude' => $lat,
                'dropoff_longitude' => $lng,
                'dropoff_address' => $payload['dropoff_address'] ?? $detail->dropoff_address,
                'dropoff_building_name' => $payload['dropoff_building_name'] ?? $detail->dropoff_building_name,
                'dropoff_apartment_number' => $payload['dropoff_apartment_number'] ?? $detail->dropoff_apartment_number,
                'dropoff_notes' => $payload['dropoff_notes'] ?? $detail->dropoff_notes,
                // New location: driver must arrive again.
                'dropoff_arrived_at' => null,
                'dropoff_arrived_latitude' => null,
                'dropoff_arrived_longitude' => null,
            ])->save();

            // Reset wait clock so cancel wait restarts after re-arrival.
            $order->forceFill(['dropoff_wait_started_at' => null])->save();

            $newDistance = round(((float) ($order->distance_km ?? 0)) + $extraKm, 2);
            $newSubtotal = round(((float) $order->subtotal) + $changeFee, 2);
            $newTotal = round(((float) $order->total) + $changeFee, 2);
            $priorChange = (float) ($order->location_change_fee ?? 0);
            $priorKm = (float) ($order->location_change_km ?? 0);

            $breakdown = is_array($order->pricing_breakdown) ? $order->pricing_breakdown : [];
            $breakdown['location_change'] = [
                'extra_km' => $extraKm,
                'per_km_rate' => $perKm,
                'location_change_fee' => $changeFee,
                'app_commission_shown' => $commissionShown,
                'cumulative_location_change_fee' => round($priorChange + $changeFee, 2),
                'cumulative_location_change_km' => round($priorKm + $extraKm, 2),
            ];

            $cashPatch = [];
            if ($order->payment_method === 'cash') {
                $cashPatch['cash_to_collect'] = $newTotal;
            }

            $order->forceFill(array_merge([
                'distance_km' => $newDistance,
                'subtotal' => $newSubtotal,
                'total' => $newTotal,
                'location_change_fee' => round($priorChange + $changeFee, 2),
                'location_change_km' => round($priorKm + $extraKm, 2),
                'per_km_rate' => $order->per_km_rate ?? $perKm,
                'pricing_breakdown' => $breakdown,
            ], $cashPatch))->save();

            return [
                'order' => $order->fresh(OrderApiPresenter::RELATIONS),
                'location_change' => [
                    'extra_km' => $extraKm,
                    'per_km_rate' => $perKm,
                    'location_change_fee' => $changeFee,
                    'app_commission_shown' => $commissionShown,
                    'new_subtotal' => $newSubtotal,
                    'new_total' => $newTotal,
                ],
            ];
        });

        /** @var Order $order */
        $order = $result['order'];
        $this->payments->announceOrder($order);

        if ($order->driver_id) {
            $driver = $order->driver ?? User::query()->find($order->driver_id);
            if ($driver) {
                $this->notifications->push($driver, [
                    'title_en' => 'Drop-off location updated',
                    'title_ar' => 'تم تحديث موقع التسليم',
                    'body_en' => "Order {$order->id}: recipient moved the delivery point. Open the trip for new directions.",
                    'body_ar' => "الطلب {$order->id}: غيّر المستلم نقطة التسليم. افتح الرحلة للاتجاهات الجديدة.",
                    'route' => '/orders/'.$order->id,
                    'data' => [
                        'type' => 'dropoff_changed',
                        'order_id' => $order->id,
                        'extra_km' => $result['location_change']['extra_km'],
                    ],
                ]);
            }
        }

        return [
            'order' => $this->present($order),
            'location_change' => $result['location_change'],
        ];
    }

    private function assertCanChangeDropoff(User $user, Order $order, ?string $detailId): void
    {
        if ((int) $order->status_id !== OrderStatus::PICKED_UP) {
            throw ApiException::make('invalid_status', 'Dropoff can only be changed while the order is picked_up.', 422, [
                'current_status' => OrderStatus::codeFromId((int) $order->status_id),
            ]);
        }

        $isOwner = (int) $order->user_id === (int) $user->id;
        $userPhone = PhoneNumber::uae((string) ($user->phone ?? ''));
        $isReceiver = $order->details->contains(function (OrderDetail $d) use ($userPhone, $detailId) {
            if ($detailId !== null && strtoupper((string) $d->id) !== $detailId) {
                return false;
            }
            $recv = PhoneNumber::uae((string) ($d->receiver_phone ?? ''));

            return $recv !== '' && $userPhone !== '' && hash_equals($recv, $userPhone);
        });

        if (! $isOwner && ! $isReceiver) {
            throw ApiException::make('forbidden', 'Only the customer or receiver can change the dropoff.', 403);
        }

        $detail = $this->resolveDropoffDetail($order, $detailId);
        if ($detail->dropoff_arrived_at === null) {
            throw ApiException::make(
                'driver_not_arrived',
                'Dropoff can only be changed after the driver has arrived at the current delivery stop.',
                422,
            );
        }
        if ($detail->delivered_at !== null) {
            throw ApiException::make('already_delivered', 'This dropoff is already completed.', 422);
        }
    }

    private function resolveDropoffDetail(Order $order, ?string $detailId): OrderDetail
    {
        if ($detailId !== null) {
            $detail = $order->details->first(
                fn (OrderDetail $d) => strtoupper((string) $d->id) === $detailId
            );
            if (! $detail) {
                throw ApiException::make('not_found', 'Order detail not found.', 404);
            }

            return $detail;
        }

        $open = collect(OrderRoute::dropoffs($order))->first(fn (array $s) => ! $s['done']);
        if ($open === null) {
            throw ApiException::make('not_found', 'No open dropoff on this order.', 404);
        }

        return $order->details->first(
            fn (OrderDetail $d) => in_array($d->id, $open['detail_ids'], true)
        ) ?? throw ApiException::make('not_found', 'Order detail not found.', 404);
    }
}
