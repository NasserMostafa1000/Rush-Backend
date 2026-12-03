<?php

namespace App\Business\Services\Concerns;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\Payment;
use App\Data\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stripe webhook handling and paid intents.
 */
trait HandlesStripeEvents
{
    public function handleStripeWebhook(string $payload, ?string $signature): array
    {
        $event = $this->stripe->constructEvent($payload, $signature);
        $type = $event->type ?? null;

        if ($type === 'payment_intent.succeeded') {
            $intent = $event->data->object ?? null;
            $intentId = is_object($intent) ? ($intent->id ?? null) : null;
            if ($intentId) {
                $this->markIntentPaid((string) $intentId, is_object($intent) ? ($intent->id ?? null) : null);
            }
        }

        if ($type === 'payment_intent.payment_failed') {
            $intent = $event->data->object ?? null;
            $intentId = is_object($intent) ? ($intent->id ?? null) : null;
            if ($intentId) {
                Payment::query()
                    ->where('stripe_payment_intent_id', $intentId)
                    ->update(['status' => 'failed']);
            }
        }

        return ['received' => true];
    }

    /** Test/helper: simulate Stripe success for a payment intent. */
    public function markIntentPaid(string $intentId, ?string $transactionId = null): void
    {
        DB::transaction(function () use ($intentId, $transactionId) {
            $payment = Payment::query()
                ->where('stripe_payment_intent_id', $intentId)
                ->lockForUpdate()
                ->first();

            if (! $payment || $payment->isPaid()) {
                return;
            }

            $payment->forceFill([
                'status' => 'paid',
                'paid_at' => now('UTC'),
                'transaction_id' => $transactionId ?: $intentId,
            ])->save();

            $order = Order::query()->lockForUpdate()->find($payment->order_id);
            if (! $order) {
                return;
            }

            $becameAwaitingDriver = false;
            if ((int) $order->status_id === OrderStatus::PENDING_PAYMENT) {
                $this->transitionOrder($order, OrderStatus::AWAITING_DRIVER, 'Payment confirmed by Stripe ? waiting for driver acceptance');
                $becameAwaitingDriver = true;
            }

            $user = User::query()->find($payment->user_id);
            if ($user) {
                $this->notifications->push($user, [
                    'title_en' => 'Payment successful',
                    'title_ar' => '?? ????? ?????',
                    'body_en' => "Payment for order {$order->id} was confirmed.",
                    'body_ar' => "?? ????? ??? ????? {$order->id}.",
                    'route' => '/orders/'.$order->id,
                    'data' => ['type' => 'payment_success', 'order_id' => $order->id],
                ]);
            }

            if ($becameAwaitingDriver) {
                $this->notifications->notifyApprovedDriversNewOrder($order->fresh());
            }
        });
    }
}
