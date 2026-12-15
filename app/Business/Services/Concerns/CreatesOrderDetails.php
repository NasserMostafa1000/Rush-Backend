<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Support\RushId;
use App\Data\Models\DeliveryPreference;
use App\Data\Models\DeliverySpeed;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\Service;
use App\Data\Models\ServiceTransportation;

/**
 * Order detail rows and catalog lookups used when creating an order.
 */
trait CreatesOrderDetails
{
    private function createDetail(Order $order, int $serviceId, array $row, int $index, ?string $invoicePath): OrderDetail
    {
        $transportationId = $this->resolveTransportationId($row['transportation'] ?? $row['transportation_id'] ?? null, $index);
        $preferenceId = $this->resolvePreferenceId($row['delivery_preference'] ?? $row['delivery_preference_id'] ?? null, $index);
        $speedId = $this->resolveSpeedId($row['delivery_speed'] ?? $row['delivery_speed_id'] ?? null, $index);

        $required = [
            'pickup_latitude', 'pickup_longitude', 'dropoff_latitude', 'dropoff_longitude',
            'sender_name', 'sender_phone', 'receiver_name', 'receiver_phone',
        ];
        foreach ($required as $field) {
            if (! array_key_exists($field, $row) || $row[$field] === null || $row[$field] === '') {
                throw ApiException::make('validation_failed', "details[{$index}].{$field} is required.", 422);
            }
        }

        $storeName = $row['store_name'] ?? null;
        $shoppingRequest = $row['shopping_request'] ?? null;
        if ($serviceId === Service::PERSONAL_SHOPPING) {
            if ($storeName === null || $storeName === '') {
                throw ApiException::make('store_name_required', "details[{$index}].store_name is required for personal shopping.", 422);
            }
            if ($shoppingRequest === null || $shoppingRequest === '') {
                throw ApiException::make('shopping_request_required', "details[{$index}].shopping_request is required for personal shopping.", 422);
            }
            if (! array_key_exists('expected_order_value', $row) || $row['expected_order_value'] === null || $row['expected_order_value'] === '') {
                throw ApiException::make('expected_order_value_required', "details[{$index}].expected_order_value is required for personal shopping.", 422);
            }
        }

        $inside = $row['inside_the_package'] ?? null;
        if ($serviceId !== Service::PERSONAL_SHOPPING && ($inside === null || $inside === '')) {
            throw ApiException::make('inside_required', "details[{$index}].inside_the_package is required.", 422);
        }

        return OrderDetail::query()->create([
            'id' => $this->uniqueRushId(OrderDetail::class),
            'order_id' => $order->id,
            'position' => $index,
            'transportation_id' => $transportationId,
            'delivery_preference_id' => $preferenceId,
            'delivery_speed_id' => $speedId,
            'minutes' => isset($row['minutes']) ? (int) $row['minutes'] : null,
            'pickup_latitude' => $row['pickup_latitude'],
            'pickup_longitude' => $row['pickup_longitude'],
            'dropoff_latitude' => $row['dropoff_latitude'],
            'dropoff_longitude' => $row['dropoff_longitude'],
            'pickup_address' => $row['pickup_address'] ?? null,
            'pickup_building_name' => $this->clip($row['pickup_building_name'] ?? null, 120),
            'pickup_apartment_number' => $this->clip($row['pickup_apartment_number'] ?? null, 40),
            'pickup_place_type' => $this->placeType($row['pickup_place_type'] ?? null),
            'dropoff_address' => $row['dropoff_address'] ?? null,
            'dropoff_building_name' => $this->clip($row['dropoff_building_name'] ?? null, 120),
            'dropoff_apartment_number' => $this->clip($row['dropoff_apartment_number'] ?? null, 40),
            'dropoff_place_type' => $this->placeType($row['dropoff_place_type'] ?? null),
            'package_size' => $row['package_size'] ?? null,
            'pickup_notes' => $this->clip($row['pickup_notes'] ?? null, 200),
            'dropoff_notes' => $this->clip($row['dropoff_notes'] ?? null, 200),
            'store_name' => $storeName,
            'shopping_request' => $shoppingRequest,
            'is_already_paid' => array_key_exists('is_already_paid', $row) ? (bool) $row['is_already_paid'] : null,
            'expected_order_value' => $row['expected_order_value'] ?? null,
            'invoice_image_path' => $invoicePath,
            'sender_name' => (string) $row['sender_name'],
            'sender_phone' => (string) $row['sender_phone'],
            'receiver_name' => (string) $row['receiver_name'],
            'receiver_phone' => (string) $row['receiver_phone'],
            'inside_the_package' => $inside,
            'collect_payment' => (bool) ($row['collect_payment'] ?? false),
            // Goods value is independent of who pays the shipping.
            'collect_amount' => (float) ($row['collect_amount'] ?? 0) > 0
                ? round((float) $row['collect_amount'], 2)
                : null,
        ]);
    }

    private function resolveServiceId(mixed $value): int
    {
        if ($value === null || $value === '') {
            throw ApiException::make('service_required', 'service is required (id or name/code).', 422);
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! Service::query()->where('id', $id)->exists()) {
                throw ApiException::make('service_invalid', 'Unknown service id.', 422);
            }

            return $id;
        }

        $name = strtolower(trim((string) $value));
        $map = [
            'send a package' => Service::SEND_A_PACKAGE,
            'send_a_package' => Service::SEND_A_PACKAGE,
            'send_package' => Service::SEND_A_PACKAGE,
            'receive a package' => Service::RECEIVE_A_PACKAGE,
            'receive_a_package' => Service::RECEIVE_A_PACKAGE,
            'receive_package' => Service::RECEIVE_A_PACKAGE,
            'personal shopping' => Service::PERSONAL_SHOPPING,
            'personal_shopping' => Service::PERSONAL_SHOPPING,
            'package from market' => Service::PERSONAL_SHOPPING,
            'request delivery' => Service::REQUEST_DELIVERY,
            'request_delivery' => Service::REQUEST_DELIVERY,
        ];

        if (! isset($map[$name])) {
            throw ApiException::make('service_invalid', 'Unknown service. Use id or name.', 422);
        }

        return $map[$name];
    }

    private function resolveTransportationId(mixed $value, int $index): int
    {
        if ($value === null || $value === '') {
            throw ApiException::make('transportation_required', "details[{$index}].transportation is required.", 422);
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! ServiceTransportation::query()->where('id', $id)->exists()) {
                throw ApiException::make('transportation_invalid', "details[{$index}].transportation is invalid.", 422);
            }

            return $id;
        }

        $code = strtolower(trim((string) $value));
        $row = ServiceTransportation::query()->where('code', $code)->first();
        if (! $row) {
            throw ApiException::make('transportation_invalid', "details[{$index}].transportation must be car or motorcycle.", 422);
        }

        return (int) $row->id;
    }

    private function resolvePreferenceId(mixed $value, int $index): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! DeliveryPreference::query()->where('id', $id)->exists()) {
                throw ApiException::make('delivery_preference_invalid', "details[{$index}].delivery_preference is invalid.", 422);
            }

            return $id;
        }

        $code = strtolower(trim((string) $value));
        $row = DeliveryPreference::query()->where('code', $code)->first();
        if (! $row) {
            throw ApiException::make('delivery_preference_invalid', "details[{$index}].delivery_preference is invalid.", 422);
        }

        return (int) $row->id;
    }

    private function resolveSpeedId(mixed $value, int $index): int
    {
        if ($value === null || $value === '') {
            throw ApiException::make('delivery_speed_required', "details[{$index}].delivery_speed is required (standard|rush).", 422);
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! in_array($id, [DeliverySpeed::STANDARD, DeliverySpeed::RUSH], true)) {
                throw ApiException::make('delivery_speed_invalid', "details[{$index}].delivery_speed is invalid.", 422);
            }

            return $id;
        }

        try {
            return DeliverySpeed::idFromCode((string) $value);
        } catch (\InvalidArgumentException) {
            throw ApiException::make('delivery_speed_invalid', "details[{$index}].delivery_speed must be standard or rush.", 422);
        }
    }

    /** @param  class-string<Order>|class-string<OrderDetail>  $model */
    private function uniqueRushId(string $model): string
    {
        for ($i = 0; $i < 20; $i++) {
            $id = RushId::generate();
            if (! $model::query()->where('id', $id)->exists()) {
                return $id;
            }
        }

        throw ApiException::make('server_error', 'Could not allocate order id.', 500);
    }

    private function clip(mixed $value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_substr((string) $value, 0, $max);
    }

    /** Home or work: the app labels the unit number apartment or office. */
    private function placeType(mixed $value): ?string
    {
        $v = strtolower(trim((string) $value));

        return in_array($v, ['home', 'work'], true) ? $v : null;
    }
}
