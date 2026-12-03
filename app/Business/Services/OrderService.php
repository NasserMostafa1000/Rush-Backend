<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use App\Business\Presenters\OrderApiPresenter;
use App\Business\Support\RushId;
use App\Data\Models\DeliveryPreference;
use App\Data\Models\DeliverySpeed;
use App\Data\Models\Order;
use App\Data\Models\OrderDetail;
use App\Data\Models\OrderStatus;
use App\Data\Models\OrderStatusEvent;
use App\Data\Models\Service;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly PromoCodeService $promos,
        private readonly LoyaltyService $loyalty,
        private readonly CloudflareR2Service $r2,
        private readonly NotificationService $notifications,
        private readonly OrderApiPresenter $orderPresenter,
        private readonly SmartCache $cache,
    ) {
    }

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
            $invoicePath = $this->r2->upload($invoiceImage, 'invoices');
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
                'offer_expires_at' => $initialStatus === OrderStatus::AWAITING_DRIVER
                    ? now('UTC')->addMinutes(\App\Data\Models\AppSetting::intValue('order.offer_timeout_minutes', 15))
                    : null,
                'offer_notify_count' => $initialStatus === OrderStatus::AWAITING_DRIVER ? 1 : 0,
            ]);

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
                $user->forceFill([
                    'loyalty_points' => max(0, (int) $user->loyalty_points - $loyaltyPoints),
                ])->save();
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
        if ((int) $order->status_id === OrderStatus::AWAITING_DRIVER) {
            $this->notifications->notifyApprovedDriversNewOrder($order);
        }

        $presented = $this->present($order);
        $this->cache->onOrderCreated((int) $user->id, $presented);

        return [
            'order' => $presented,
            'payment' => $this->payments->presentPayment($payment),
        ];
    }

    public function show(User $user, string $orderId): array
    {
        $cached = $this->cache->getOrder($orderId);
        if (is_array($cached)) {
            // Ownership check without full hydrate when possible.
            $owned = Order::query()
                ->where('id', strtoupper($orderId))
                ->where('user_id', $user->id)
                ->exists();
            if ($owned) {
                return ['order' => $cached];
            }
        }

        $order = $this->findOwned($user, $orderId);
        $presented = $this->present($order);
        $this->cache->putOrder($presented);

        return ['order' => $presented];
    }

    /**
     * @param  array{scope?: string|null, search?: string|null, page?: int|null, per_page?: int|null}  $filters
     * @return array{orders: list<array>, meta: array}
     */
    public function index(User $user, array $filters = []): array
    {
        $scope = $filters['scope'] ?? null;
        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(50, max(1, (int) ($filters['per_page'] ?? 20)));

        $cacheKey = $this->cache->userOrdersListKey((int) $user->id, $scope, $search, $page, $perPage);
        $cached = $this->cache->get($cacheKey);
        if (is_array($cached) && isset($cached['orders'], $cached['meta'])) {
            return $cached;
        }

        $query = Order::query()
            ->with(OrderApiPresenter::RELATIONS)
            ->where('user_id', $user->id)
            ->orderByDesc('ordered_at');

        if ($scope === 'active') {
            $query->whereIn('status_id', [
                OrderStatus::PENDING_PAYMENT,
                OrderStatus::CONFIRMED,
                OrderStatus::AWAITING_CASH,
                OrderStatus::AWAITING_DRIVER,
                OrderStatus::DRIVER_ASSIGNED,
                OrderStatus::PICKED_UP,
            ]);
        } elseif ($scope === 'history') {
            $query->whereIn('status_id', [
                OrderStatus::DELIVERED,
                OrderStatus::CANCELLED,
            ]);
        }

        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(id) LIKE ?', [$like])
                    ->orWhereHas('details', function ($d) use ($like) {
                        $d->whereRaw('LOWER(COALESCE(pickup_address, \'\')) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(dropoff_address, \'\')) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(COALESCE(store_name, \'\')) LIKE ?', [$like]);
                    });
            });
        }

        $total = (clone $query)->count();
        $orders = $query->forPage($page, $perPage)->get();

        $payload = [
            'orders' => $orders->map(function (Order $o) {
                $row = $this->present($o);
                $this->cache->putOrder($row);

                return $row;
            })->values()->all(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => ($page * $perPage) < $total,
            ],
        ];

        // Cache first-page / common list shapes for smart prepend/patch later.
        $this->cache->put($cacheKey, $payload);

        return $payload;
    }

    /**
     * Live-ish tracking payload for the customer (poll-friendly).
     *
     * @return array{tracking: array}
     */
    public function tracking(User $user, string $orderId): array
    {
        $order = $this->findOwned($user, $orderId);
        $order->loadMissing(['driver.driverProfile', 'driver.driverVehicles.transportation', 'status']);

        $status = OrderStatus::codeFromId((int) $order->status_id);
        $driverPayload = $this->present($order)['driver'] ?? null;

        $location = null;
        if ($order->driver) {
            $profile = $order->driver->driverProfile;
            $lat = $order->driver->latitude ?? $profile?->last_latitude;
            $lng = $order->driver->longitude ?? $profile?->last_longitude;
            if ($lat !== null && $lng !== null) {
                $location = [
                    'latitude' => (string) $lat,
                    'longitude' => (string) $lng,
                    'updated_at' => ($order->driver->location_updated_at ?? $profile?->last_online_at)?->utc()->toIso8601String(),
                ];
            }
        }

        return [
            'tracking' => [
                'order_id' => $order->id,
                'status' => $status,
                'status_id' => (int) $order->status_id,
                'can_call_driver' => $driverPayload !== null && filled($driverPayload['phone'] ?? null),
                'driver' => $driverPayload,
                'driver_location' => $location,
                'estimated_pickup_minutes' => $order->estimated_pickup_minutes,
                'estimated_delivery_minutes' => $order->estimated_delivery_minutes,
                'picked_up_at' => $order->picked_up_at?->utc()->toIso8601String(),
                'delivered_at' => $order->delivered_at?->utc()->toIso8601String(),
            ],
        ];
    }

    public function cancel(User $user, string $orderId, string $cancellationReason): array
    {
        $reason = trim($cancellationReason);
        if ($reason === '') {
            throw ApiException::make('cancellation_reason_required', 'cancellation_reason is required.', 422);
        }

        $order = $this->findOwned($user, $orderId);
        $statusId = (int) $order->status_id;

        if (! OrderStatus::isCancellable($statusId)) {
            throw ApiException::make(
                'cannot_cancel',
                'Order cannot be cancelled in its current status. Cancellation is only allowed before a driver accepts the order.',
                422,
                ['current_status' => OrderStatus::codeFromId($statusId)],
            );
        }

        // Refund first (Stripe → original payment method). Unpaid intents are voided.
        $refund = $this->payments->refundForCancelledOrder($order, $reason);

        DB::transaction(function () use ($order, $user, $reason, $refund) {
            // Restore redeemed loyalty points.
            if ((int) $order->loyalty_points_redeemed > 0) {
                $owner = User::query()->lockForUpdate()->find($order->user_id);
                if ($owner) {
                    $owner->forceFill([
                        'loyalty_points' => (int) $owner->loyalty_points + (int) $order->loyalty_points_redeemed,
                    ])->save();
                }
            }

            // Release promo redemption so the code is not burned by a cancelled order.
            if ($order->promo_code_id) {
                $redemption = \App\Data\Models\PromoCodeRedemption::query()
                    ->where('promo_code_id', $order->promo_code_id)
                    ->where('order_id', $order->id)
                    ->first();
                if ($redemption) {
                    $redemption->delete();
                    \App\Data\Models\PromoCode::query()
                        ->where('id', $order->promo_code_id)
                        ->where('times_redeemed', '>', 0)
                        ->decrement('times_redeemed');
                }
            }

            $this->payments->transitionOrder($order, OrderStatus::CANCELLED, 'Cancelled by customer: '.$reason);
            $order->forceFill([
                'cancelled_at' => now('UTC'),
                'cancellation_reason' => $reason,
                'refund_status' => $refund['refund_status'],
            ])->save();
        });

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

    private function findOwned(User $user, string $orderId): Order
    {
        $order = Order::query()
            ->with(OrderApiPresenter::RELATIONS)
            ->where('id', strtoupper($orderId))
            ->where('user_id', $user->id)
            ->first();

        if (! $order) {
            throw ApiException::make('not_found', 'Order not found.', 404);
        }

        return $order;
    }

    private function createDetail(Order $order, int $serviceId, array $row, int $index, ?string $invoicePath): OrderDetail
    {
        $transportationId = $this->resolveTransportationId($row['transportation'] ?? $row['transportation_id'] ?? null, $index);
        $preferenceId = $this->resolvePreferenceId($row['delivery_preference'] ?? $row['delivery_preference_id'] ?? null, $index);
        $speedId = $this->resolveSpeedId($row['delivery_speed'] ?? $row['delivery_speed_id'] ?? null, $index);

        $required = [
            'pickup_latitude', 'pickup_longitude', 'dropoff_latitude', 'dropoff_longitude',
            'sender_name', 'sender_phone', 'receiver_name', 'receiver_phone',
        ];
        foreach ($required as $field) {
            if (! array_key_exists($field, $row) || $row[$field] === null || $row[$field] === '') {
                throw ApiException::make('validation_failed', "details[{$index}].{$field} is required.", 422);
            }
        }

        $storeName = $row['store_name'] ?? null;
        $shoppingRequest = $row['shopping_request'] ?? null;
        if ($serviceId === Service::PERSONAL_SHOPPING) {
            if ($storeName === null || $storeName === '') {
                throw ApiException::make('store_name_required', "details[{$index}].store_name is required for personal shopping.", 422);
            }
            if ($shoppingRequest === null || $shoppingRequest === '') {
                throw ApiException::make('shopping_request_required', "details[{$index}].shopping_request is required for personal shopping.", 422);
            }
            if (! array_key_exists('expected_order_value', $row) || $row['expected_order_value'] === null || $row['expected_order_value'] === '') {
                throw ApiException::make('expected_order_value_required', "details[{$index}].expected_order_value is required for personal shopping.", 422);
            }
        }

        $inside = $row['inside_the_package'] ?? null;
        if ($serviceId !== Service::PERSONAL_SHOPPING && ($inside === null || $inside === '')) {
            throw ApiException::make('inside_required', "details[{$index}].inside_the_package is required.", 422);
        }

        return OrderDetail::query()->create([
            'id' => $this->uniqueRushId(OrderDetail::class),
            'order_id' => $order->id,
            'transportation_id' => $transportationId,
            'delivery_preference_id' => $preferenceId,
            'delivery_speed_id' => $speedId,
            'minutes' => isset($row['minutes']) ? (int) $row['minutes'] : null,
            'pickup_latitude' => $row['pickup_latitude'],
            'pickup_longitude' => $row['pickup_longitude'],
            'dropoff_latitude' => $row['dropoff_latitude'],
            'dropoff_longitude' => $row['dropoff_longitude'],
            'pickup_address' => $row['pickup_address'] ?? null,
            'pickup_building_name' => $this->clip($row['pickup_building_name'] ?? null, 120),
            'pickup_apartment_number' => $this->clip($row['pickup_apartment_number'] ?? null, 40),
            'dropoff_address' => $row['dropoff_address'] ?? null,
            'dropoff_building_name' => $this->clip($row['dropoff_building_name'] ?? null, 120),
            'dropoff_apartment_number' => $this->clip($row['dropoff_apartment_number'] ?? null, 40),
            'package_size' => $row['package_size'] ?? null,
            'pickup_notes' => $this->clip($row['pickup_notes'] ?? null, 200),
            'dropoff_notes' => $this->clip($row['dropoff_notes'] ?? null, 200),
            'store_name' => $storeName,
            'shopping_request' => $shoppingRequest,
            'is_already_paid' => array_key_exists('is_already_paid', $row) ? (bool) $row['is_already_paid'] : null,
            'expected_order_value' => $row['expected_order_value'] ?? null,
            'invoice_image_path' => $invoicePath,
            'sender_name' => (string) $row['sender_name'],
            'sender_phone' => (string) $row['sender_phone'],
            'receiver_name' => (string) $row['receiver_name'],
            'receiver_phone' => (string) $row['receiver_phone'],
            'inside_the_package' => $inside,
        ]);
    }

    private function resolveServiceId(mixed $value): int
    {
        if ($value === null || $value === '') {
            throw ApiException::make('service_required', 'service is required (id or name/code).', 422);
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! Service::query()->where('id', $id)->exists()) {
                throw ApiException::make('service_invalid', 'Unknown service id.', 422);
            }

            return $id;
        }

        $name = strtolower(trim((string) $value));
        $map = [
            'send a package' => Service::SEND_A_PACKAGE,
            'send_a_package' => Service::SEND_A_PACKAGE,
            'send_package' => Service::SEND_A_PACKAGE,
            'receive a package' => Service::RECEIVE_A_PACKAGE,
            'receive_a_package' => Service::RECEIVE_A_PACKAGE,
            'receive_package' => Service::RECEIVE_A_PACKAGE,
            'personal shopping' => Service::PERSONAL_SHOPPING,
            'personal_shopping' => Service::PERSONAL_SHOPPING,
            'package from market' => Service::PERSONAL_SHOPPING,
            'request delivery' => Service::REQUEST_DELIVERY,
            'request_delivery' => Service::REQUEST_DELIVERY,
        ];

        if (! isset($map[$name])) {
            throw ApiException::make('service_invalid', 'Unknown service. Use id or name.', 422);
        }

        return $map[$name];
    }

    private function resolveTransportationId(mixed $value, int $index): int
    {
        if ($value === null || $value === '') {
            throw ApiException::make('transportation_required', "details[{$index}].transportation is required.", 422);
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! ServiceTransportation::query()->where('id', $id)->exists()) {
                throw ApiException::make('transportation_invalid', "details[{$index}].transportation is invalid.", 422);
            }

            return $id;
        }

        $code = strtolower(trim((string) $value));
        $row = ServiceTransportation::query()->where('code', $code)->first();
        if (! $row) {
            throw ApiException::make('transportation_invalid', "details[{$index}].transportation must be car or motorcycle.", 422);
        }

        return (int) $row->id;
    }

    private function resolvePreferenceId(mixed $value, int $index): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! DeliveryPreference::query()->where('id', $id)->exists()) {
                throw ApiException::make('delivery_preference_invalid', "details[{$index}].delivery_preference is invalid.", 422);
            }

            return $id;
        }

        $code = strtolower(trim((string) $value));
        $row = DeliveryPreference::query()->where('code', $code)->first();
        if (! $row) {
            throw ApiException::make('delivery_preference_invalid', "details[{$index}].delivery_preference is invalid.", 422);
        }

        return (int) $row->id;
    }

    private function resolveSpeedId(mixed $value, int $index): int
    {
        if ($value === null || $value === '') {
            throw ApiException::make('delivery_speed_required', "details[{$index}].delivery_speed is required (standard|rush).", 422);
        }

        if (is_numeric($value)) {
            $id = (int) $value;
            if (! in_array($id, [DeliverySpeed::STANDARD, DeliverySpeed::RUSH], true)) {
                throw ApiException::make('delivery_speed_invalid', "details[{$index}].delivery_speed is invalid.", 422);
            }

            return $id;
        }

        try {
            return DeliverySpeed::idFromCode((string) $value);
        } catch (\InvalidArgumentException) {
            throw ApiException::make('delivery_speed_invalid', "details[{$index}].delivery_speed must be standard or rush.", 422);
        }
    }

    /** @param  class-string<Order>|class-string<OrderDetail>  $model */
    private function uniqueRushId(string $model): string
    {
        for ($i = 0; $i < 20; $i++) {
            $id = RushId::generate();
            if (! $model::query()->where('id', $id)->exists()) {
                return $id;
            }
        }

        throw ApiException::make('server_error', 'Could not allocate order id.', 500);
    }

    private function clip(mixed $value, int $max): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_substr((string) $value, 0, $max);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Order $order): array
    {
        return $this->orderPresenter->present($order);
    }
}
