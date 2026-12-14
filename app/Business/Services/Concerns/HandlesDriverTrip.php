<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Support\DriverQueue;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderDriverDecline;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Accept and reject actions for drivers.
 */
trait HandlesDriverTrip
{
    /**
     * Race-safe accept: row lock + status/driver_id re-check so two drivers
     * cannot take the same order (including multi-detail / multi-store orders).
     *
     * @return array{order: array}
     */
    public function accept(User $driver, string $orderId): array
    {
        $this->assertOnlineApproved($driver);

        $order = DB::transaction(function () use ($driver, $orderId) {
            // Lock the driver so two taps cannot take two orders at once.
            DriverProfile::query()->where('user_id', $driver->id)->lockForUpdate()->first();
            $order = Order::query()
                ->where('id', strtoupper($orderId))
                ->lockForUpdate()
                ->first();

            if (! $order) {
                throw ApiException::make('not_found', 'Order not found.', 404);
            }

            // Rush needs a free driver; Standard queues up to DriverQueue::max().
            if (! DriverQueue::canTake($driver, $order)) {
                throw ApiException::make('driver_busy', __('api.driver_busy'), 409);
            }

            if ((int) $order->status_id !== OrderStatus::AWAITING_DRIVER || $order->driver_id !== null) {
                throw ApiException::make('order_unavailable', 'Order is no longer available.', 409, [
                    'current_status' => OrderStatus::codeFromId((int) $order->status_id),
                ]);
            }

            $transportationId = $this->currentTransportationId($driver);
            if (! $transportationId) {
                throw ApiException::make('vehicle_required', 'Add a vehicle before accepting orders.', 422);
            }

            $matches = $order->details()->where('transportation_id', $transportationId)->exists();
            if (! $matches) {
                throw ApiException::make(
                    'transportation_mismatch',
                    'Your vehicle type does not match this order.',
                    422,
                );
            }

            // Atomic claim — second concurrent transaction still sees old row under lock.
            $claimed = Order::query()
                ->where('id', $order->id)
                ->where('status_id', OrderStatus::AWAITING_DRIVER)
                ->whereNull('driver_id')
                ->update([
                    'driver_id' => $driver->id,
                    'queue_position' => DriverQueue::nextPosition((int) $driver->id),
                ]);

            if ($claimed !== 1) {
                throw ApiException::make('order_unavailable', 'Order is no longer available.', 409);
            }

            $order->refresh();
            $this->payments->transitionOrder($order, OrderStatus::DRIVER_ASSIGNED, 'Driver accepted the order');

            return $order->fresh([
                'service', 'status', 'promoCode', 'driver',
                'details.transportation', 'details.deliveryPreference', 'details.deliverySpeed',
                'statusEvents.status', 'payments',
            ]);
        });

        $this->notifications->notifyDriverAccepted($order);

        return ['order' => $this->orders->present($order)];
    }

    /**
     * Decline an awaiting offer (order stays available for other matching drivers).
     *
     * @return array{ok: true, order_id: string}
     */
    public function reject(User $driver, string $orderId): array
    {
        $this->assertOnlineApproved($driver);

        $order = Order::query()
            ->where('id', strtoupper($orderId))
            ->where('status_id', OrderStatus::AWAITING_DRIVER)
            ->whereNull('driver_id')
            ->first();

        if (! $order) {
            throw ApiException::make('order_unavailable', 'Order is no longer available to decline.', 409);
        }

        OrderDriverDecline::query()->firstOrCreate([
            'order_id' => $order->id,
            'user_id' => $driver->id,
        ]);

        return [
            'ok' => true,
            'order_id' => $order->id,
        ];
    }
}
