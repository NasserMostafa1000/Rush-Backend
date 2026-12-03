<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderDriverDecline;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Accept, reject, pickup and delivery actions for drivers.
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
            if ($driver->activeDriverOrders()->exists()) {
                throw ApiException::make('driver_busy', __('api.driver_busy'), 409);
            }

            $order = Order::query()
                ->where('id', strtoupper($orderId))
                ->lockForUpdate()
                ->first();

            if (! $order) {
                throw ApiException::make('not_found', 'Order not found.', 404);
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
                ->update(['driver_id' => $driver->id]);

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

        $customer = User::query()->find($order->user_id);
        if ($customer) {
            $this->notifications->push($customer, [
                'title_en' => 'Driver assigned',
                'title_ar' => 'تم تعيين سائق',
                'body_en' => "A driver accepted order {$order->id}.",
                'body_ar' => "قبل سائق الطلب {$order->id}.",
                'route' => '/orders/'.$order->id,
                'data' => [
                    'type' => 'driver_assigned',
                    'order_id' => $order->id,
                    'driver_id' => $driver->public_id,
                ],
            ]);
        }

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

    /**
     * @return array{order: array}
     */
    public function markPickedUp(User $driver, string $orderId): array
    {
        $order = $this->findAssigned($driver, $orderId);

        if ((int) $order->status_id !== OrderStatus::DRIVER_ASSIGNED) {
            throw ApiException::make('invalid_status', 'Order must be driver_assigned to mark picked up.', 422, [
                'current_status' => OrderStatus::codeFromId((int) $order->status_id),
            ]);
        }

        $this->payments->transitionOrder($order, OrderStatus::PICKED_UP, 'Driver picked up the package');
        $order->forceFill(['picked_up_at' => now('UTC')])->save();

        $customer = User::query()->find($order->user_id);
        if ($customer) {
            $this->notifications->push($customer, [
                'title_en' => 'Order picked up',
                'title_ar' => 'تم استلام الطلب',
                'body_en' => "Order {$order->id} was picked up.",
                'body_ar' => "تم استلام الطلب {$order->id}.",
                'route' => '/orders/'.$order->id,
                'data' => ['type' => 'order_picked_up', 'order_id' => $order->id],
            ]);
        }

        return ['order' => $this->orders->present($order->fresh([
            'service', 'status', 'promoCode', 'driver',
            'details.transportation', 'details.deliveryPreference', 'details.deliverySpeed',
            'statusEvents.status', 'payments',
        ]))];
    }

    /**
     * @return array{order: array}
     */
    public function markDelivered(User $driver, string $orderId, ?UploadedFile $proof = null): array
    {
        $order = $this->findAssigned($driver, $orderId);

        if ((int) $order->status_id !== OrderStatus::PICKED_UP) {
            throw ApiException::make('invalid_status', 'Order must be picked_up to mark delivered.', 422, [
                'current_status' => OrderStatus::codeFromId((int) $order->status_id),
            ]);
        }

        // Snapshot admin-configured earning at delivery time (dashboard rate).
        $earning = $this->driverEarnings->amount();
        $updates = [
            'delivered_at' => now('UTC'),
            'driver_earning_amount' => $earning,
        ];
        if ($proof) {
            $updates['delivery_proof_path'] = $this->r2->upload($proof, 'drivers/proofs');
        }

        $this->payments->transitionOrder($order, OrderStatus::DELIVERED, 'Driver delivered the order');
        $order->forceFill($updates)->save();

        $fresh = $order->fresh([
            'service', 'status', 'promoCode', 'driver.driverProfile', 'driver.driverVehicles.transportation',
            'details.transportation', 'details.deliveryPreference', 'details.deliverySpeed',
            'statusEvents.status', 'payments',
        ]);

        $this->wallets->ensureWallet($driver);
        $this->wallets->creditDelivery($driver, $fresh);
        $this->cod->markCollectedOnDelivery($fresh);

        return ['order' => $this->orders->present($fresh->fresh([
            'service', 'status', 'promoCode', 'driver.driverProfile', 'driver.driverVehicles.transportation',
            'details.transportation', 'details.deliveryPreference', 'details.deliverySpeed',
            'statusEvents.status', 'payments',
        ]))];
    }
}
