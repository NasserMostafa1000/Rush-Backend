<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Business\Services\Concerns\ChangesDropoff;
use App\Business\Services\Concerns\ClosesOrders;
use App\Business\Services\Concerns\CreatesOrderDetails;
use App\Business\Services\Concerns\ReadsOrders;
use App\Business\Support\TripRules;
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
    use ChangesDropoff;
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
        private readonly H3Service $h3,
        private readonly RoadDistanceService $roads,
        private readonly SavedAddressService $savedAddresses,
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

        $details = $this->normalizeCollector($details, $payer);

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
        [$distance, $subtotal, $payload] = $this->verifyRoadDistance($serviceId, $payload, $details, $subtotal, $distance);
        [$subtotal, $payload] = $this->applyMinOrderFee($payload, $subtotal);
        [$subtotal, $payload] = $this->applyRushFee($payload, $details, $subtotal);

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

            $pricing = $this->initialPricingSnapshot($serviceId, $payload, $subtotal, $distance);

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
                'per_km_rate' => $pricing['per_km_rate'],
                'distance_fee' => $pricing['distance_fee'],
                'vehicle_fee' => $pricing['vehicle_fee'],
                'app_commission' => $pricing['app_commission'],
            'rush_fee' => $payload['rush_fee'] ?? 0,
                'pricing_breakdown' => $pricing['pricing_breakdown'],
                'estimated_pickup_minutes' => $payload['estimated_pickup_minutes'] ?? null,
                'estimated_delivery_minutes' => $payload['estimated_delivery_minutes'] ?? null,
                'ordered_at' => now('UTC'),
                'offer_expires_at' => null,
                'offer_notify_count' => 0,
                'offer_search_radius_m' => TripRules::DEFAULT_OFFER_RADIUS_M,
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

            $payment = $this->payments->createForOrder(
                $order,
                $user,
                $paymentMethod,
                $paymentMethod === 'card' ? ($payload['saved_card_id'] ?? null) : null,
            );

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

        // Keep the customer's own place in their saved addresses (deduped).
        $this->savedAddresses->rememberFromOrder($user, $serviceId, $details);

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
            'offer_search_radius_m' => TripRules::DEFAULT_OFFER_RADIUS_M,
            'offer_radius_expanded_at' => null,
        ])->save();
    }

    /**
     * Exactly one receiver collects payment when payer = receiver (the one the
     * customer picked, else the last drop-off); none when the sender pays.
     *
     * @param  array<int, mixed>  $details
     * @return array<int, mixed>
     */
    private function normalizeCollector(array $details, string $payer): array
    {
        $picked = null;
        foreach ($details as $i => $row) {
            if (is_array($row) && ! empty($row['collect_payment']) && $picked === null) {
                $picked = $i;
            }
        }
        if ($payer === 'receiver' && $picked === null) {
            $picked = array_key_last($details);
        }
        foreach ($details as $i => $row) {
            if (is_array($row)) {
                $details[$i]['collect_payment'] = $payer === 'receiver' && $i === $picked;
            }
        }

        return $details;
    }

    /**
     * Server-side street distance (Google Routes) instead of trusting the app.
     * Sum of pickup→dropoff per detail, same as the app. When it disagrees
     * with the app beyond a small tolerance, the server distance wins and the
     * distance fee / subtotal are corrected by the difference. If Google is
     * unavailable the app's value is kept (logged).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, mixed>  $details
     * @return array{0: ?float, 1: float, 2: array<string, mixed>}
     */
    private function verifyRoadDistance(int $serviceId, array $payload, array $details, float $subtotal, ?float $distance): array
    {
        if (! $this->roads->enabled()) {
            return [$distance, $subtotal, $payload];
        }
        $serverKm = 0.0;
        foreach ($details as $row) {
            if (! is_array($row) || ! isset($row['pickup_latitude'], $row['pickup_longitude'], $row['dropoff_latitude'], $row['dropoff_longitude'])) {
                continue;
            }
            $km = $this->roads->km(
                (float) $row['pickup_latitude'], (float) $row['pickup_longitude'],
                (float) $row['dropoff_latitude'], (float) $row['dropoff_longitude'],
            );
            if ($km === null) {
                \Illuminate\Support\Facades\Log::warning('Road distance unavailable; keeping app distance', ['app_km' => $distance]);

                return [$distance, $subtotal, $payload];
            }
            $serverKm += $km;
        }
        $serverKm = round($serverKm, 2);
        if ($serverKm <= 0) {
            return [$distance, $subtotal, $payload];
        }
        $appKm = $distance ?? 0.0;
        if (abs($serverKm - $appKm) <= max(0.5, $serverKm * 0.10)) {
            return [$distance, $subtotal, $payload];
        }

        $snapshot = $this->initialPricingSnapshot($serviceId, $payload, $subtotal, $distance);
        $perKm = (float) ($snapshot['per_km_rate'] ?? 0);
        $oldFee = (float) ($snapshot['distance_fee'] ?? 0);
        $newFee = TripRules::distanceFee($serverKm, $perKm);
        $payload['distance_fee'] = $newFee;
        \Illuminate\Support\Facades\Log::info('Road distance corrected', ['app_km' => $appKm, 'server_km' => $serverKm, 'fee_delta' => $newFee - $oldFee]);

        return [$serverKm, max(0.0, round($subtotal + $newFee - $oldFee, 2)), $payload];
    }

    /**
     * Fixed minimum order fee from the dashboard, added on top of the km price.
     * New apps send `base_fee` (already in their subtotal); older apps do not,
     * so the server adds it. A different amount from the app is corrected.
     *
     * @param  array<string, mixed>  $payload
     * @return array{0: float, 1: array<string, mixed>}
     */
    /**
     * Flat Rush In Minutes fee from the dashboard. It goes to the app and is
     * deducted from the driver. New apps send `rush_fee` (already in their
     * subtotal); older apps do not, so the server adds it.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, mixed>  $details
     * @return array{0: float, 1: array<string, mixed>}
     */
    private function applyRushFee(array $payload, array $details, float $subtotal): array
    {
        $first = is_array($details[0] ?? null) ? $details[0] : [];
        $isRush = strtolower((string) ($first['delivery_speed'] ?? 'standard')) === 'rush';
        $fee = $isRush ? TripRules::rushFee() : 0.0;
        $sent = isset($payload['rush_fee']) ? (float) $payload['rush_fee'] : 0.0;
        $payload['rush_fee'] = $fee;

        return [max(0.0, round($subtotal + $fee - $sent, 2)), $payload];
    }

    private function applyMinOrderFee(array $payload, float $subtotal): array
    {
        $fee = TripRules::minOrderFee();
        $sent = isset($payload['base_fee']) ? (float) $payload['base_fee'] : 0.0;
        $payload['base_fee'] = $fee;

        return [max(0.0, round($subtotal + $fee - $sent, 2)), $payload];
    }

    /**
     * Snapshot fee lines from client payload and/or catalog rates.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *   per_km_rate: float|null,
     *   distance_fee: float|null,
     *   vehicle_fee: float|null,
     *   app_commission: float,
     *   pricing_breakdown: array<string, mixed>
     * }
     */
    private function initialPricingSnapshot(int $serviceId, array $payload, float $subtotal, ?float $distance): array
    {
        $service = Service::query()->find($serviceId);
        $speed = 'standard';
        $first = is_array($payload['details'][0] ?? null) ? $payload['details'][0] : [];
        if (isset($first['delivery_speed'])) {
            $speed = strtolower((string) $first['delivery_speed']);
        }
        $perKm = 0.0;
        if ($service) {
            // Rush In Minutes is a flat fee (rush_fee); km rate is per vehicle.
            $perKm = TripRules::kmRate($service, $this->vehicleCode($first));
        }

        $distanceFee = isset($payload['distance_fee'])
            ? (float) $payload['distance_fee']
            : ($distance !== null ? TripRules::distanceFee($distance, $perKm) : null);
        // The flat vehicle surcharge was replaced by per-vehicle km prices.
        $vehicleFee = null;
        $commission = isset($payload['app_commission'])
            ? (float) $payload['app_commission']
            : TripRules::appCommission();

        $breakdown = [
            'per_km_rate' => $perKm > 0 ? round($perKm, 2) : null,
            'base_fee' => round((float) ($payload['base_fee'] ?? 0), 2),
            'distance_km' => $distance,
            'distance_fee' => $distanceFee,
            'vehicle_fee' => $vehicleFee,
            'app_commission' => round($commission, 2),
            'rush_fee' => round((float) ($payload['rush_fee'] ?? 0), 2),
            'delivery_speed' => $speed,
            'subtotal' => round($subtotal, 2),
        ];

        return [
            'per_km_rate' => $perKm > 0 ? round($perKm, 2) : null,
            'distance_fee' => $distanceFee,
            'vehicle_fee' => $vehicleFee,
            'app_commission' => round($commission, 2),
            'pricing_breakdown' => $breakdown,
        ];
    }

    /** @param  array<string, mixed>  $detail */
    private function vehicleCode(array $detail): ?string
    {
        $v = $detail['transportation'] ?? $detail['transportation_id'] ?? null;
        if (is_numeric($v)) {
            return \App\Data\Models\ServiceTransportation::query()->whereKey((int) $v)->value('code');
        }

        return is_string($v) ? strtolower($v) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Order $order): array
    {
        return $this->orderPresenter->present($order);
    }
}
