<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Business\Services\Concerns\ClosesOrders;
use App\Business\Services\Concerns\CreatesOrderDetails;
use App\Business\Services\Concerns\ReadsOrders;
use App\Data\Models\AppSetting;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\OrderStatusEvent;
use App\Data\Models\Service;
use App\Data\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class OrderService
{
    use ClosesOrders;
    use CreatesOrderDetails;
    use ReadsOrders;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly PromoCodeService $promos,
        private readonly LoyaltyService $loyalty,
        private readonly LoyaltyPointsService $points,
        private readonly CloudflareR2Service $r2,
        private readonly NotificationService $notifications,
        private readonly OrderApiPresenter $orderPresenter,
        private readonly SmartCache $cache,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{order: array, payment: array|null}
     */
    public function create(User $user, array $payload, ?UploadedFile $invoiceImage = null): array
    {
        $serviceId = $this->resolveServiceId($payload['service'] ?? null);
        $details = $payload['details'] ?? null;

        if (! is_array($details) || $details === []) {
            throw ApiException::make('details_required', 'At least one order detail is required.', 422);
        }

        $paymentMethod = strtolower((string) ($payload['payment_method'] ?? 'card'));
        if (! in_array($paymentMethod, ['card', 'cash'], true)) {
            throw ApiException::make('payment_method_invalid', 'payment_method must be card or cash.', 422);
        }

        $payer = strtolower((string) ($payload['payer'] ?? 'sender'));
        if (! in_array($payer, ['sender', 'receiver'], true)) {
            throw ApiException::make('payer_invalid', 'payer must be sender or receiver.', 422);
        }

        $pickupTiming = strtolower((string) ($payload['pickup_timing'] ?? 'asap'));
        if (! in_array($pickupTiming, ['asap', 'scheduled'], true)) {
            throw ApiException::make('pickup_timing_invalid', 'pickup_timing must be asap or scheduled.', 422);
        }

        if ($pickupTiming === 'scheduled' && empty($payload['scheduled_pickup_at'])) {
            throw ApiException::make('scheduled_pickup_required', 'scheduled_pickup_at is required when pickup_timing=scheduled.', 422);
        }

        $subtotal = (float) ($payload['subtotal'] ?? $payload['total'] ?? 0);
        $tip = (float) ($payload['tip_amount'] ?? 0);
        $distance = isset($payload['distance_km']) ? (float) $payload['distance_km'] : null;

        $promoResult = $this->promos->resolveForUser($payload['promo_code'] ?? null, $user, $subtotal);
        $discount = (float) $promoResult['discount'];
        $afterPromo = max(0.0, $subtotal - $discount);

        $loyaltyPointsRequested = (int) ($payload['loyalty_points_to_redeem'] ?? 0);
        $loyaltyResult = $this->loyalty->redeem($user, $loyaltyPointsRequested, $afterPromo);
        $loyaltyDiscount = (float) $loyaltyResult['discount'];
        $loyaltyPoints = (int) $loyaltyResult['points'];

        $total = max(0.0, round($afterPromo - $loyaltyDiscount + $tip, 2));

        $invoicePath = null;
        if ($serviceId === Service::PERSONAL_SHOPPING && $invoiceImage) {
            $invoicePath = $this->r2->upload($invoiceImage, 'invoices', $user->id);
        }

        $result = DB::transaction(function () use (
            $user, $serviceId, $payload, $details, $paymentMethod, $payer, $pickupTiming,
            $subtotal, $tip, $distance, $discount, $loyaltyDiscount, $loyaltyPoints, $total,
            $promoResult, $invoicePath
        ) {
            $orderId = $this->uniqueRushId(Order::class);

            // Card unpaid → pending_payment. Paid/free or cash → waiting for a driver to accept.
            $initialStatus = $paymentMethod === 'cash'
                ? OrderStatus::AWAITING_DRIVER
                : ($total <= 0 ? OrderStatus::AWAITING_DRIVER : OrderStatus::PENDING_PAYMENT);

            $order = Order::query()->create([
                'id' => $orderId,
                'user_id' => $user->id,
                'service_id' => $serviceId,
                'status_id' => $initialStatus,
                'total' => $total,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'tip_amount' => $tip,
                'loyalty_discount_amount' => $loyaltyDiscount,
                'loyalty_points_redeemed' => $loyaltyPoints,
                'promo_code_id' => $promoResult['promo']?->id,
                'payment_method' => $paymentMethod,
                'payer' => $payer,
                'pickup_timing' => $pickupTiming,
                'scheduled_pickup_at' => $payload['scheduled_pickup_at'] ?? null,
                'distance_km' => $distance,
                'estimated_pickup_minutes' => $payload['estimated_pickup_minutes'] ?? null,
                'estimated_delivery_minutes' => $payload['estimated_delivery_minutes'] ?? null,
                'ordered_at' => now('UTC'),
                'offer_expires_at' => null,
                'offer_notify_count' => 0,
            ]);

            if ($initialStatus === OrderStatus::AWAITING_DRIVER) {
                $this->scheduleOffer($order);
            }

            OrderStatusEvent::query()->create([
                'order_id' => $order->id,
                'status_id' => $initialStatus,
                'note' => 'Order created',
                'occurred_at' => now('UTC'),
            ]);

            foreach ($details as $index => $row) {
                if (! is_array($row)) {
                    throw ApiException::make('details_invalid', "details[{$index}] must be an object.", 422);
                }
                $this->createDetail($order, $serviceId, $row, $index, $index === 0 ? $invoicePath : null);
            }

            if ($promoResult['promo']) {
                $this->promos->redeem($promoResult['promo'], $user, $order->id, $discount);
            }

            if ($loyaltyPoints > 0) {
                $this->points->spend($user, $loyaltyPoints, $order->id);
            }

            $payment = $this->payments->createForOrder($order, $user, $paymentMethod);

            if ($paymentMethod === 'cash' || $payment->isPaid()) {
                // already in awaiting_cash / confirmed
            }

            $this->notifications->push($user, [
                'title_en' => 'Order created',
                'title_ar' => 'تم إنشاء الطلب',
                'body_en' => "Order {$order->id} was created.",
                'body_ar' => "تم إنشاء الطلب {$order->id}.",
                'route' => '/orders/'.$order->id,
                'data' => ['type' => 'order_created', 'order_id' => $order->id],
            ]);

            return [
                $order->load([
                    'service',
                    'status',
                    'promoCode',
                    'details.transportation',
                    'details.deliveryPreference',
                    'details.deliverySpeed',
                    'statusEvents.status',
                    'payments',
                ]),
                $payment,
            ];
        });

        [$order, $payment] = $result;

        // Cash/free orders start as awaiting_driver → nearby matching vehicle drivers (H3).
        // A later scheduled order is offered by the scheduler shortly before its time.
        if ((int) $order->status_id === OrderStatus::AWAITING_DRIVER && $order->offer_notify_count > 0) {
            $this->notifications->notifyApprovedDriversNewOrder($order);
        }

        $presented = $this->present($order);
        $this->cache->onOrderCreated((int) $user->id, $presented);

        return [
            'order' => $presented,
            'payment' => $this->payments->presentPayment($payment),
        ];
    }

    /** Starts the driver search window; the first offer goes out now unless the order is scheduled later. */
    public function scheduleOffer(Order $order): void
    {
        $start = $order->offerStartsAt();
        $order->forceFill([
            'offer_expires_at' => $start->copy()->addMinutes(AppSetting::intValue('order.offer_timeout_minutes', 15)),
            'offer_notify_count' => $start->lte(now('UTC')) ? 1 : 0,
        ])->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Order $order): array
    {
        return $this->orderPresenter->present($order);
    }
}
