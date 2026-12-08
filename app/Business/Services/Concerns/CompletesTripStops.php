<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Business\Support\OrderRoute;
use App\Business\Support\PhoneNumber;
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
    /**
     * @return array{order: array}
     */
    public function markPickedUp(User $driver, string $orderId, ?string $detailId = null): array
    {
        $this->findAssigned($driver, $orderId);

        $done = DB::transaction(function () use ($driver, $orderId, $detailId) {
            $order = $this->lockAssigned($driver, $orderId);
            $stops = $this->stopsToComplete(OrderRoute::pickups($order), $detailId);
            if ($stops === [] && $detailId !== null) {
                return [];
            }
            if ((int) $order->status_id !== OrderStatus::DRIVER_ASSIGNED) {
                throw ApiException::make('invalid_status', 'Order must be driver_assigned to mark picked up.', 422, [
                    'current_status' => OrderStatus::codeFromId((int) $order->status_id),
                ]);
            }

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
            $order = $this->lockAssigned($driver, $orderId);
            $stops = $this->stopsToComplete(OrderRoute::dropoffs($order), $detailId);
            if ($stops === [] && $detailId !== null) {
                return [];
            }
            if ((int) $order->status_id !== OrderStatus::PICKED_UP) {
                throw ApiException::make('invalid_status', 'Order must be picked_up to mark delivered.', 422, [
                    'current_status' => OrderStatus::codeFromId((int) $order->status_id),
                ]);
            }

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
            'driver_earning_amount' => $this->driverEarnings->amount(),
            'delivery_proof_path' => $proofPath,
        ], fn ($value) => $value !== null))->save();

        $fresh = $this->freshTrip($order->id);
        $this->wallets->ensureWallet($driver);
        $this->wallets->creditDelivery($driver, $fresh);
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
