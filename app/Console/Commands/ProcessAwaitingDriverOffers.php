<?php

namespace App\Console\Commands;

use App\Business\Services\NotificationService;
use App\Business\Services\PaymentService;
use App\Business\Support\TripRules;
use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessAwaitingDriverOffers extends Command
{
    protected $signature = 'rush:process-awaiting-driver-offers';

    protected $description = 'Expand offer radius, re-notify nearby drivers, or expire stale awaiting_driver offers';

    public function handle(NotificationService $notifications, PaymentService $payments): int
    {
        $timeoutMinutes = AppSetting::intValue('order.offer_timeout_minutes', 15);
        $renotifyMinutes = AppSetting::intValue('order.offer_renotify_minutes', 5);
        $expandStep = TripRules::offerExpandStepMeters();
        $expandInterval = TripRules::offerExpandIntervalSeconds();
        $now = now('UTC');

        $orders = Order::query()
            ->with(['details', 'service', 'payments'])
            ->where('status_id', OrderStatus::AWAITING_DRIVER)
            ->whereNull('driver_id')
            ->get();

        $renotified = 0;
        $expanded = 0;
        $expired = 0;

        foreach ($orders as $order) {
            $startsAt = $order->offerStartsAt();
            if ($startsAt->gt($now)) {
                continue; // Scheduled for later: drivers are not asked yet.
            }

            if ($order->offer_expires_at === null) {
                $order->forceFill([
                    'offer_expires_at' => $startsAt->copy()->addMinutes($timeoutMinutes),
                    'offer_search_radius_m' => (int) ($order->offer_search_radius_m ?: TripRules::DEFAULT_OFFER_RADIUS_M),
                ])->save();
            }

            if ($order->offer_expires_at !== null && $order->offer_expires_at->lte($now)) {
                $closed = DB::transaction(function () use ($payments, $order, $now) {
                    $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();
                    if (! $locked || (int) $locked->status_id !== OrderStatus::AWAITING_DRIVER) {
                        return false; // A driver accepted or the customer cancelled meanwhile.
                    }
                    $order->setRawAttributes($locked->getAttributes(), true);

                    $refund = $payments->refundForCancelledOrder($order, 'No driver available (offer timeout)');
                    $payments->transitionOrder($order, OrderStatus::CANCELLED, 'No driver accepted before offer timeout');
                    $order->forceFill([
                        'cancelled_at' => $now,
                        'cancellation_reason' => 'No driver available (offer timeout)',
                        'cancelled_by' => 'system',
                        'refund_status' => $refund['refund_status'] ?? $order->refund_status,
                    ])->save();

                    return true;
                });
                if ($closed) {
                    $notifications->notifyNoDriverFound($order);
                    $expired++;
                }

                continue;
            }

            $radius = max(
                TripRules::DEFAULT_OFFER_RADIUS_M,
                (int) ($order->offer_search_radius_m ?: TripRules::DEFAULT_OFFER_RADIUS_M)
            );

            // The low-rating wait is over: tell those drivers once, right away.
            if (\App\Business\Support\DriverRatingPriority::releaseDue($order)) {
                $notifications->notifyApprovedDriversNewOrder($order, $radius, onlyLowRated: true);
                $renotified++;
            }
            $lastExpand = $order->offer_radius_expanded_at ?? $startsAt;
            $shouldExpand = $lastExpand->copy()->addSeconds($expandInterval)->lte($now);

            // Stop growing at the max radius; keep re-notifying inside it.
            if ($shouldExpand && $radius >= TripRules::maxOfferRadiusMeters()) {
                $shouldExpand = false;
            }

            if ($shouldExpand) {
                $radius = min($radius + $expandStep, TripRules::maxOfferRadiusMeters());
                $order->forceFill([
                    'offer_search_radius_m' => $radius,
                    'offer_radius_expanded_at' => $now,
                ])->save();
                $notifications->notifyApprovedDriversNewOrder($order, $radius);
                $order->forceFill([
                    'offer_notify_count' => (int) $order->offer_notify_count + 1,
                ])->save();
                $expanded++;
                $renotified++;

                continue;
            }

            $minutesSinceOrder = $startsAt->diffInMinutes($now);
            $expectedNotifies = 1 + intdiv(max(0, $minutesSinceOrder), max(1, $renotifyMinutes));
            if ((int) $order->offer_notify_count < $expectedNotifies) {
                $notifications->notifyApprovedDriversNewOrder($order, $radius);
                $order->forceFill([
                    'offer_notify_count' => (int) $order->offer_notify_count + 1,
                ])->save();
                $renotified++;
            }
        }

        $this->info("expanded={$expanded} renotified={$renotified} expired={$expired}");

        return self::SUCCESS;
    }
}
