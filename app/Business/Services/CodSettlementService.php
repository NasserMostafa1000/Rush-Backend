<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;
use App\Data\Models\UserRole;

class CodSettlementService
{
    /**
     * Mark cash collection expectations when a cash order is delivered.
     */
    public function markCollectedOnDelivery(Order $order): void
    {
        if ($order->payment_method !== 'cash') {
            $order->forceFill([
                'cash_settlement_status' => 'not_applicable',
                'cash_to_collect' => null,
            ])->save();

            return;
        }

        // Driver keeps the cash; the app commission is taken from the driver
        // wallet at delivery, so nothing is left to remit.
        $order->forceFill([
            'cash_to_collect' => $order->total,
            'cash_settlement_status' => 'settled',
            'cash_settled_at' => now('UTC'),
        ])->save();
    }

    /**
     * @return array{cod: array}
     */
    public function driverSummary(User $driver): array
    {
        $pending = Order::query()
            ->where('driver_id', $driver->id)
            ->where('payment_method', 'cash')
            ->where('status_id', OrderStatus::DELIVERED)
            ->where('cash_settlement_status', 'pending');

        $count = (clone $pending)->count();
        $amount = (float) (clone $pending)->sum('cash_to_collect');

        $orders = (clone $pending)
            ->orderByDesc('delivered_at')
            ->limit(50)
            ->get(['id', 'total', 'cash_to_collect', 'delivered_at', 'cash_settlement_status'])
            ->map(fn (Order $o) => [
                'order_id' => $o->id,
                'cash_to_collect' => number_format((float) $o->cash_to_collect, 2, '.', ''),
                'delivered_at' => $o->delivered_at?->utc()->toIso8601String(),
                'status' => $o->cash_settlement_status,
            ])
            ->values()
            ->all();

        return [
            'cod' => [
                'pending_orders' => $count,
                'pending_amount' => number_format($amount, 2, '.', ''),
                'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
                'orders' => $orders,
            ],
        ];
    }

    /**
     * @return array{order: array}
     */
    public function settle(string $orderId, User $admin): array
    {
        if ((int) $admin->user_role_id !== UserRole::ADMIN) {
            throw ApiException::make('forbidden', 'Admin only.', 403);
        }

        $order = Order::query()->where('id', strtoupper($orderId))->first();
        if (! $order) {
            throw ApiException::make('not_found', 'Order not found.', 404);
        }
        if ($order->payment_method !== 'cash') {
            throw ApiException::make('not_cash', 'Order is not a cash order.', 422);
        }
        if ((int) $order->status_id !== OrderStatus::DELIVERED) {
            throw ApiException::make('not_delivered', 'Only delivered cash orders can be settled.', 422);
        }
        if ($order->cash_settlement_status === 'settled') {
            throw ApiException::make('already_settled', 'Cash already settled.', 422);
        }

        $order->forceFill([
            'cash_settlement_status' => 'settled',
            'cash_settled_at' => now('UTC'),
        ])->save();

        return [
            'order' => [
                'id' => $order->id,
                'cash_to_collect' => number_format((float) $order->cash_to_collect, 2, '.', ''),
                'cash_settlement_status' => $order->cash_settlement_status,
                'cash_settled_at' => $order->cash_settled_at?->utc()->toIso8601String(),
            ],
        ];
    }
}
