<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Business\Services\Concerns\HandlesStripeEvents;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\OrderStatusEvent;
use App\Data\Models\Payment;
use App\Data\Models\User;
use App\Events\OrderStatusChanged;
use App\Listeners\RefreshOrderSmartCache;
use Illuminate\Support\Str;
use Throwable;

class PaymentService
{
    use HandlesStripeEvents;

    public function __construct(
        private readonly StripePaymentGateway $stripe,
        private readonly NotificationService $notifications,
        private readonly LoyaltyPointsService $points,
        private readonly SavedCardService $cards,
    ) {}

    public function createForOrder(Order $order, User $user, string $method, ?string $savedCardId = null): Payment
    {
        $method = strtolower($method);
        $amount = (float) $order->total;

        if ($method === 'cash') {
            return Payment::query()->create([
                'public_id' => (string) Str::ulid(),
                'order_id' => $order->id,
                'user_id' => $user->id,
                'provider' => 'cash',
                'method' => 'cash',
                'status' => 'pending',
                'amount' => $amount,
                'currency' => config('services.stripe.currency', 'aed'),
            ]);
        }

        $currency = config('services.stripe.currency', 'aed');
        $minor = (int) round($amount * 100);
        if ($minor < 1) {
            // Zero-total orders (full promo/points) - mark paid immediately.
            return Payment::query()->create([
                'public_id' => (string) Str::ulid(),
                'order_id' => $order->id,
                'user_id' => $user->id,
                'provider' => 'stripe',
                'method' => 'card',
                'status' => 'paid',
                'amount' => 0,
                'currency' => $currency,
                'paid_at' => now('UTC'),
                'transaction_id' => 'FREE-'.$order->id,
            ]);
        }

        if ($savedCardId) {
            return $this->chargeSavedCard($order, $user, $savedCardId, $amount, $minor, $currency);
        }

        $intent = $this->stripe->createPaymentIntent($minor, $currency, [
            'order_id' => $order->id,
            'user_id' => (string) $user->id,
        ]);

        return Payment::query()->create([
            'public_id' => (string) Str::ulid(),
            'order_id' => $order->id,
            'user_id' => $user->id,
            'provider' => 'stripe',
            'method' => 'card',
            'status' => 'requires_action',
            'amount' => $amount,
            'currency' => $currency,
            'stripe_payment_intent_id' => $intent['id'],
            'stripe_client_secret' => $intent['client_secret'],
            'meta' => ['stripe_status' => $intent['status']],
        ]);
    }

    /**
     * Pay with a saved card while the customer is in the app. The amount is
     * the order total stored on the server. The order is marked paid only by
     * the payment_intent.succeeded webhook; 3-D Secure (requires_action) is
     * finished in the app with the returned client secret.
     */
    private function chargeSavedCard(Order $order, User $user, string $savedCardId, float $amount, int $minor, string $currency): Payment
    {
        $card = $this->cards->forCharge($user, $savedCardId);
        $intent = $this->stripe->chargeSavedCard(
            $minor,
            $currency,
            (string) $user->stripe_customer_id,
            $card->stripe_payment_method_id,
            ['order_id' => $order->id, 'user_id' => (string) $user->id, 'saved_card' => $card->public_id],
            'rush-order-'.$order->id.'-charge',
        );

        return Payment::query()->create([
            'public_id' => (string) Str::ulid(),
            'order_id' => $order->id,
            'user_id' => $user->id,
            'provider' => 'stripe',
            'method' => 'card',
            'status' => $intent['status'] === 'requires_payment_method' ? 'failed' : 'requires_action',
            'amount' => $amount,
            'currency' => $currency,
            'stripe_payment_intent_id' => $intent['id'],
            'stripe_client_secret' => $intent['client_secret'],
            'meta' => [
                'stripe_status' => $intent['status'],
                'saved_card_id' => $card->public_id,
                'card' => $card->brand.' '.$card->last4,
                'error' => $intent['error'],
            ],
        ]);
    }

    public function paymentStatus(User $user, string $orderId): array
    {
        $order = Order::query()
            ->with(['payments', 'status'])
            ->where('id', strtoupper($orderId))
            ->where('user_id', $user->id)
            ->first();

        if (! $order) {
            throw ApiException::make('not_found', 'Order not found.', 404);
        }

        $payment = $order->payments->sortByDesc('id')->first();
        $paid = $payment?->isPaid() === true
            || in_array((int) $order->status_id, [
                OrderStatus::CONFIRMED,
                OrderStatus::AWAITING_DRIVER,
                OrderStatus::DRIVER_ASSIGNED,
                OrderStatus::PICKED_UP,
                OrderStatus::DELIVERED,
                OrderStatus::AWAITING_CASH,
            ], true);

        return [
            'order_id' => $order->id,
            'order_status' => OrderStatus::codeFromId((int) $order->status_id),
            'paid' => $paid,
            'success' => $paid,
            'payment' => $payment ? $this->presentPayment($payment) : null,
        ];
    }

    /**
     * Refund/cancel payment for a cancelled order.
     * Paid card payments are refunded to the original Stripe payment method.
     *
     * @return array{refund_status: string, payment: array|null}
     */
    public function refundForCancelledOrder(Order $order, ?string $reason = null): array
    {
        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $payment) {
            return ['refund_status' => 'not_required', 'payment' => null];
        }

        if ($payment->isRefunded()) {
            return ['refund_status' => 'refunded', 'payment' => $this->presentPayment($payment)];
        }

        if (! $payment->isPaid()) {
            if ($payment->method === 'card' && $payment->stripe_payment_intent_id) {
                $this->stripe->cancelPaymentIntent($payment->stripe_payment_intent_id);
            }
            $payment->forceFill(['status' => 'cancelled'])->save();

            return ['refund_status' => 'not_required', 'payment' => $this->presentPayment($payment->fresh())];
        }

        // Paid ? refund to original payment method.
        if ((float) $payment->amount <= 0) {
            $payment->forceFill([
                'status' => 'refunded',
                'refunded_amount' => 0,
                'refunded_at' => now('UTC'),
            ])->save();

            return ['refund_status' => 'refunded', 'payment' => $this->presentPayment($payment->fresh())];
        }

        if ($payment->method !== 'card' || ! $payment->stripe_payment_intent_id) {
            // Cash already collected would be handled manually; COD unpaid needs no refund.
            return ['refund_status' => 'manual', 'payment' => $this->presentPayment($payment)];
        }

        $refund = $this->stripe->createRefund(
            $payment->stripe_payment_intent_id,
            (int) round((float) $payment->amount * 100),
            $reason,
        );

        $payment->forceFill([
            'status' => 'refunded',
            'stripe_refund_id' => $refund['id'],
            'refunded_amount' => $payment->amount,
            'refunded_at' => now('UTC'),
            'meta' => array_merge($payment->meta ?? [], [
                'refund_id' => $refund['id'],
                'refund_status' => $refund['status'],
                'refund_reason' => $reason,
            ]),
        ])->save();

        return ['refund_status' => 'refunded', 'payment' => $this->presentPayment($payment->fresh())];
    }

    public function transitionOrder(Order $order, int $statusId, ?string $note = null): void
    {
        $order->forceFill(['status_id' => $statusId])->save();

        OrderStatusEvent::query()->create([
            'order_id' => $order->id,
            'status_id' => $statusId,
            'note' => $note,
            'occurred_at' => now('UTC'),
        ]);

        $this->announceOrder($order);

        if ($statusId === OrderStatus::CANCELLED) {
            $this->points->refundOrder($order);
        }

        if ($statusId === OrderStatus::DELIVERED) {
            $user = User::query()->find($order->user_id);
            if ($user) {
                $this->points->onOrderDelivered($user);
                $this->notifications->push($user, [
                    'title_en' => 'Order delivered',
                    'title_ar' => 'تم تسليم الطلب',
                    'body_en' => "Order {$order->id} has been delivered.",
                    'body_ar' => "تم تسليم الطلب {$order->id}.",
                    'route' => '/orders/'.$order->id,
                    'data' => ['type' => 'order_delivered', 'order_id' => $order->id],
                ]);
            }
        }
    }

    /** Tell the open apps the order moved. A websocket outage must not fail the action. */
    public function announceOrder(Order $order): void
    {
        $event = new OrderStatusChanged($order->fresh(['driver']), OrderStatus::codeFromId((int) $order->status_id));
        try {
            event($event);
        } catch (Throwable $e) {
            report($e);
            app(RefreshOrderSmartCache::class)->handle($event);
        }
    }

    public function presentPayment(Payment $p): array
    {
        return [
            'id' => $p->public_id,
            'order_id' => $p->order_id,
            'method' => $p->method,
            'status' => $p->status,
            'amount' => (string) $p->amount,
            'currency' => $p->currency,
            'client_secret' => $p->stripe_client_secret,
            'stripe_status' => $p->meta['stripe_status'] ?? null,
            'saved_card_id' => $p->meta['saved_card_id'] ?? null,
            'card' => $p->meta['card'] ?? null,
            'error' => $p->meta['error'] ?? null,
            'publishable_key' => $p->method === 'card' ? config('services.stripe.key') : null,
            'transaction_id' => $p->transaction_id,
            'refund_id' => $p->stripe_refund_id,
            'refunded_amount' => $p->refunded_amount !== null ? (string) $p->refunded_amount : null,
            'refunded_at' => $p->refunded_at?->utc()->toIso8601String(),
            'paid_at' => $p->paid_at?->utc()->toIso8601String(),
            'created_at' => $p->created_at?->utc()->toIso8601String(),
        ];
    }
}
