<?php

namespace App\Observers;

use App\Business\Cache\SmartCache;
use App\Business\Presenters\OrderApiPresenter;
use App\Data\Models\Order;

/**
 * Covers admin Filament edits that bypass PaymentService::transitionOrder.
 */
class OrderCacheObserver
{
    public function __construct(
        private readonly SmartCache $cache,
        private readonly OrderApiPresenter $presenter,
    ) {
    }

    public function saved(Order $order): void
    {
        // Create is handled by OrderService after details are hydrated.
        if ($order->wasRecentlyCreated) {
            return;
        }

        if (! $order->wasChanged([
            'status_id',
            'driver_id',
            'total',
            'subtotal',
            'rating',
            'rating_comment',
            'cancellation_reason',
            'cancelled_at',
            'refund_status',
            'picked_up_at',
            'delivered_at',
            'driver_earning_amount',
        ])) {
            return;
        }

        $fresh = Order::query()
            ->with(OrderApiPresenter::RELATIONS)
            ->where('id', $order->id)
            ->first();

        if (! $fresh) {
            return;
        }

        $presented = $this->presenter->present($fresh);
        $this->cache->onOrderUpdated(
            (int) $fresh->user_id,
            $presented,
            $fresh->driver_id ? (int) $fresh->driver_id : null,
        );
    }

    public function deleted(Order $order): void
    {
        $this->cache->forget($this->cache->orderKey((string) $order->id));
    }
}
