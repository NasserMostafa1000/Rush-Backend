<?php

namespace App\Observers;

use App\Business\Services\NotificationService;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use Illuminate\Support\Facades\DB;

/** Covers every way an offer ends: accepted, cancelled, expired or edited by an admin. */
class OrderOfferObserver
{
    public function updated(Order $order): void
    {
        if ($order->wasChanged('status_id')
            && (int) $order->getOriginal('status_id') === OrderStatus::AWAITING_DRIVER) {
            DB::afterCommit(fn () => app(NotificationService::class)->closeDriverOffers($order));
        }
    }
}
