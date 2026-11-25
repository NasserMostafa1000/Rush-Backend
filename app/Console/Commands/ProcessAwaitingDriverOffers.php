<?php

namespace App\Console\Commands;

use App\Business\Services\NotificationService;
use App\Business\Services\PaymentService;
use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessAwaitingDriverOffers extends Command
{
    protected $signature = 'rush:process-awaiting-driver-offers';

    protected $description = 'Re-notify nearby active drivers or expire stale awaiting_driver offers';

    public function handle(NotificationService $notifications, PaymentService $payments): int
    {
        $timeoutMinutes = AppSetting::intValue('order.offer_timeout_minutes', 15);
        $renotifyMinutes = AppSetting::intValue('order.offer_renotify_minutes', 5);
        $now = now('UTC');

        $orders = Order::query()
            ->with(['details', 'service', 'payments'])
            ->where('status_id', OrderStatus::AWAITING_DRIVER)
            ->whereNull('driver_id')
            ->get();

        $renotified = 0;
        $expired = 0;

        foreach ($orders as $order) {
            $orderedAt = $order->ordered_at ?? $order->created_at;
            if (! $orderedAt) {
                continue;
            }

            if ($order->offer_expires_at === null) {
                $order->forceFill([
                    'offer_expires_at' => $orderedAt->copy()->addMinutes($timeoutMinutes),
                    'offer_notify_count' => max(1, (int) $order->offer_notify_count),
                ])->save();
            }

            if ($order->offer_expires_at !== null && $order->offer_expires_at->lte($now)) {
                DB::transaction(function () use ($payments, $order, $now) {
                    $refund = $payments->refundForCancelledOrder($order, 'No driver available (offer timeout)');
                    $payments->transitionOrder($order, OrderStatus::CANCELLED, 'No driver accepted before offer timeout');
                    $order->forceFill([
                        'cancelled_at' => $now,
                        'cancellation_reason' => 'No driver available (offer timeout)',
                        'refund_status' => $refund['refund_status'] ?? $order->refund_status,
                    ])->save();
                });
                $expired++;

                continue;
            }

            $minutesSinceOrder = $orderedAt->diffInMinutes($now);
            $expectedNotifies = 1 + intdiv(max(0, $minutesSinceOrder), max(1, $renotifyMinutes));
            if ((int) $order->offer_notify_count < $expectedNotifies) {
                $notifications->notifyApprovedDriversNewOrder($order);
                $order->forceFill([
                    'offer_notify_count' => (int) $order->offer_notify_count + 1,
                ])->save();
                $renotified++;
            }
        }

        $this->info("Renotified={$renotified} expired={$expired}");

        return self::SUCCESS;
    }
}
