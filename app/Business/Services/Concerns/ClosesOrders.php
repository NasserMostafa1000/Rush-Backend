<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\PromoCode;
use App\Data\Models\PromoCodeRedemption;
use App\Data\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Order cancellation and rating.
 */
trait ClosesOrders
{
    public function cancel(User $user, string $orderId, string $cancellationReason): array
    {
        $reason = trim($cancellationReason);
        if ($reason === '') {
            throw ApiException::make('cancellation_reason_required', 'cancellation_reason is required.', 422);
        }

        $order = $this->findOwned($user, $orderId);

        $refund = DB::transaction(function () use ($order, $reason) {
            // Same lock as a driver's accept, so only one of the two can win.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $queued = $this->isWaitingInQueue($locked);
            if (! $queued) {
                $this->assertCancellable((int) $locked->status_id);
            }
            $order->setRawAttributes($locked->getAttributes(), true);

            // Stripe → original payment method. Unpaid intents are voided.
            $refund = $this->payments->refundForCancelledOrder($order, $reason);

            // Release promo redemption so the code is not burned by a cancelled order.
            if ($order->promo_code_id) {
                $redemption = PromoCodeRedemption::query()
                    ->where('promo_code_id', $order->promo_code_id)
                    ->where('order_id', $order->id)
                    ->first();
                if ($redemption) {
                    $redemption->delete();
                    PromoCode::query()
                        ->where('id', $order->promo_code_id)
                        ->where('times_redeemed', '>', 0)
                        ->decrement('times_redeemed');
                }
            }

            $queuedDriver = $queued ? $order->driver : null;
            $this->payments->transitionOrder($order, OrderStatus::CANCELLED, 'Cancelled by customer: '.$reason);
            $order->forceFill([
                'queue_position' => null,
                'cancelled_at' => now('UTC'),
                'cancellation_reason' => $reason,
                'cancelled_by' => 'customer',
                'refund_status' => $refund['refund_status'],
            ])->save();

            return [$refund, $queuedDriver];
        });
        [$refund, $queuedDriver] = $refund;

        if ($queuedDriver) {
            $this->notifications->push($queuedDriver, [
                'title_en' => 'Order removed from your queue',
                'title_ar' => 'تم حذف طلب من قائمة انتظارك',
                'body_en' => "The customer cancelled order {$order->id} before you started it.",
                'body_ar' => "ألغى العميل الطلب {$order->id} قبل أن تبدأ فيه.",
                'data' => ['type' => 'order_cancelled', 'order_id' => $order->id],
            ]);
        }

        $this->notifications->push($user, [
            'title_en' => 'Order cancelled',
            'title_ar' => 'تم إلغاء الطلب',
            'body_en' => $refund['refund_status'] === 'refunded'
                ? "Order {$order->id} was cancelled. Refund sent to your original payment method."
                : "Order {$order->id} was cancelled.",
            'body_ar' => $refund['refund_status'] === 'refunded'
                ? "تم إلغاء الطلب {$order->id}. تم رد المبلغ إلى وسيلة الدفع الأصلية."
                : "تم إلغاء الطلب {$order->id}.",
            'route' => '/orders/'.$order->id,
            'data' => [
                'type' => 'order_cancelled',
                'order_id' => $order->id,
                'cancellation_reason' => $reason,
                'refund_status' => $refund['refund_status'],
            ],
        ]);

        $fresh = $order->fresh([
            'service', 'status', 'promoCode', 'details.transportation',
            'details.deliveryPreference', 'details.deliverySpeed', 'statusEvents.status', 'payments',
        ]);

        return [
            'order' => $this->present($fresh),
            'refund_status' => $refund['refund_status'],
            'payment' => $refund['payment'],
        ];
    }

    /**
     * A Standard order a driver accepted but has not started: it waits behind
     * the driver's current order. The customer may still cancel it.
     */
    private function isWaitingInQueue(Order $order): bool
    {
        return (int) $order->status_id === OrderStatus::DRIVER_ASSIGNED
            && $order->driver_id !== null
            && ! \App\Business\Support\DriverQueue::isCurrent($order);
    }

    private function assertCancellable(int $statusId): void
    {
        if (! OrderStatus::isCancellable($statusId)) {
            throw ApiException::make(
                'cannot_cancel',
                'Order cannot be cancelled in its current status. Cancellation is only allowed before a driver accepts the order.',
                422,
                ['current_status' => OrderStatus::codeFromId($statusId)],
            );
        }
    }

    public function rate(User $user, string $orderId, int $rating, ?string $comment = null): array
    {
        $order = $this->findOwned($user, $orderId);
        if ((int) $order->status_id !== OrderStatus::DELIVERED) {
            throw ApiException::make('not_delivered', 'Only delivered orders can be rated.', 422);
        }

        $order->forceFill([
            'rating' => max(1, min(5, $rating)),
            'rating_comment' => $comment,
        ])->save();

        $fresh = $order->fresh(OrderApiPresenter::RELATIONS);
        $presented = $this->present($fresh);
        $driverId = $fresh->driver_id ? (int) $fresh->driver_id : null;
        $this->cache->onOrderUpdated((int) $user->id, $presented, $driverId);

        if ($driverId) {
            $this->cache->invalidateDriverProfile($driverId);
            $driver = User::query()->find($driverId);
            if ($driver) {
                $stars = (int) $fresh->rating;
                $this->notifications->push($driver, [
                    'title_en' => 'New customer rating',
                    'title_ar' => 'تقييم جديد من عميل',
                    'body_en' => "Order {$fresh->id} was rated {$stars}/5.",
                    'body_ar' => "تم تقييم الطلب {$fresh->id} بـ {$stars}/5.",
                    'route' => '/ratings-feedback',
                    'data' => [
                        'category' => 'Orders',
                        'type' => 'rating',
                        'order_id' => $fresh->id,
                        'rating' => $stars,
                    ],
                ]);
            }
        }

        return ['order' => $presented];
    }
}
