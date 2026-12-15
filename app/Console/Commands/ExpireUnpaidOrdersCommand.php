<?php

namespace App\Console\Commands;

use App\Business\Services\OrderService;
use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use Illuminate\Console\Command;

/**
 * Card orders the customer never paid are cancelled after a while, so they
 * don't stay open forever. The Stripe intent is voided by the normal cancel.
 */
class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'rush:expire-unpaid-orders';

    protected $description = 'Cancel online-payment orders still unpaid after the payment window (default 30 min)';

    public function handle(OrderService $orders): int
    {
        $minutes = max(5, AppSetting::intValue('order.unpaid_cancel_minutes', 30));
        $cutoff = now('UTC')->subMinutes($minutes);
        $cancelled = 0;

        Order::query()
            ->with('user')
            ->where('status_id', OrderStatus::PENDING_PAYMENT)
            ->where('payment_method', 'card')
            ->where('ordered_at', '<=', $cutoff)
            ->orderBy('ordered_at')
            ->limit(200)
            ->get()
            ->each(function (Order $order) use ($orders, $minutes, &$cancelled) {
                if (! $order->user) {
                    return;
                }
                try {
                    $orders->cancel($order->user, $order->id, "Payment not completed within {$minutes} minutes");
                    $order->forceFill(['cancelled_by' => 'system'])->save();
                    $cancelled++;
                } catch (\Throwable $e) {
                    // Paid or picked up meanwhile: not cancellable any more.
                    report($e);
                }
            });

        $this->info("Cancelled {$cancelled} unpaid order(s).");

        return self::SUCCESS;
    }
}
