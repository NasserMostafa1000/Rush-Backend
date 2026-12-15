<?php

namespace App\Business\Support;

use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderStatus;
use Illuminate\Support\Collection;

/**
 * The places a driver visits for one order: every pickup, then every drop-off.
 * Both apps and the notifications read the trip from here, so they always agree.
 *
 * Legs sharing a pickup point are one pickup. Legs sharing a drop-off point and
 * receiver are one drop-off.
 */
class OrderRoute
{
    /** @return list<array<string, mixed>> */
    public static function stops(Order $order): array
    {
        return [...self::pickups($order), ...self::dropoffs($order)];
    }

    /** @return list<array<string, mixed>> */
    public static function pickups(Order $order): array
    {
        $allDone = in_array((int) $order->status_id, [OrderStatus::PICKED_UP, OrderStatus::DELIVERED], true);
        $groups = $order->details->groupBy(
            fn (OrderDetail $d) => $d->pickup_latitude.'|'.$d->pickup_longitude,
        );

        return self::build('pickup', $groups, $allDone);
    }

    /** @return list<array<string, mixed>> */
    public static function dropoffs(Order $order): array
    {
        $allDone = (int) $order->status_id === OrderStatus::DELIVERED;
        $groups = $order->details->groupBy(
            fn (OrderDetail $d) => implode('|', [
                $d->dropoff_latitude, $d->dropoff_longitude, $d->dropoff_apartment_number, $d->receiver_phone,
            ]),
        );

        return self::build('dropoff', $groups, $allDone);
    }

    /**
     * Where the driver is heading now; null when nobody is on the order.
     *
     * @return array<string, mixed>|null
     */
    public static function next(Order $order): ?array
    {
        if (! in_array((int) $order->status_id, [OrderStatus::DRIVER_ASSIGNED, OrderStatus::PICKED_UP], true)) {
            return null;
        }

        foreach (self::stops($order) as $stop) {
            if (! $stop['done']) {
                return $stop;
            }
        }

        return null;
    }

    /**
     * @param  Collection<string, Collection<int, OrderDetail>>  $groups
     * @return list<array<string, mixed>>
     */
    private static function build(string $type, Collection $groups, bool $allDone): array
    {
        $isPickup = $type === 'pickup';
        $doneField = $isPickup ? 'picked_up_at' : 'delivered_at';
        $total = $groups->count();

        return $groups->values()->map(function (Collection $details, int $i) use ($type, $isPickup, $doneField, $allDone, $total) {
            /** @var OrderDetail $first */
            $first = $details->first();
            $names = $details
                ->map(fn (OrderDetail $d) => $isPickup ? ($d->store_name ?: $d->sender_name) : $d->receiver_name)
                ->filter()->unique()->implode(', ');
            $doneAt = $details->max($doneField);
            $arrivedField = $isPickup ? 'pickup_arrived_at' : 'dropoff_arrived_at';
            $arrivedAt = $details->max($arrivedField);

            return [
                'type' => $type,
                'index' => $i + 1,
                'total' => $total,
                'detail_ids' => $details->pluck('id')->values()->all(),
                'name' => $names,
                'phone' => $isPickup ? $first->sender_phone : $first->receiver_phone,
                'address' => $isPickup ? $first->pickup_address : $first->dropoff_address,
                'notes' => $isPickup ? $first->pickup_notes : $first->dropoff_notes,
                'building_name' => $isPickup ? $first->pickup_building_name : $first->dropoff_building_name,
                'apartment_number' => $isPickup ? $first->pickup_apartment_number : $first->dropoff_apartment_number,
                'place_type' => $isPickup ? $first->pickup_place_type : $first->dropoff_place_type,
                'delivery_preference' => $isPickup ? null : $first->deliveryPreference?->code,
                'collect_payment' => ! $isPickup && $details->contains(fn (OrderDetail $d) => (bool) $d->collect_payment),
                'collect_amount' => $isPickup ? null : number_format((float) $details->sum(fn (OrderDetail $d) => (float) ($d->collect_amount ?? 0)), 2, '.', ''),
                'latitude' => (string) ($isPickup ? $first->pickup_latitude : $first->dropoff_latitude),
                'longitude' => (string) ($isPickup ? $first->pickup_longitude : $first->dropoff_longitude),
                'done' => $allDone || $details->every(fn (OrderDetail $d) => $d->{$doneField} !== null),
                'done_at' => $doneAt?->utc()->toIso8601String(),
                'arrived' => $details->every(fn (OrderDetail $d) => $d->{$arrivedField} !== null),
                'arrived_at' => $arrivedAt?->utc()->toIso8601String(),
            ];
        })->all();
    }
}
