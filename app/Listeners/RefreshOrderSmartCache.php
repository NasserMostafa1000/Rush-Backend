<?php

namespace App\Listeners;

use App\Business\Cache\SmartCache;
use App\Business\Presenters\OrderApiPresenter;
use App\Data\Models\Order;
use App\Events\OrderStatusChanged;

/**
 * After any status transition, refresh only that order (+ warm list patches).
 */
class RefreshOrderSmartCache
{
    public function __construct(
        private readonly SmartCache $cache,
        private readonly OrderApiPresenter $presenter,
    ) {
    }

    public function handle(OrderStatusChanged $event): void
    {
        $orderId = $event->order->id;
        $order = Order::query()
            ->with(OrderApiPresenter::RELATIONS)
            ->where('id', $orderId)
            ->first();

        if (! $order) {
            $this->cache->forget($this->cache->orderKey((string) $orderId));

            return;
        }

        $presented = $this->presenter->present($order);
        $this->cache->onOrderUpdated(
            (int) $order->user_id,
            $presented,
            $order->driver_id ? (int) $order->driver_id : null,
        );
    }
}
