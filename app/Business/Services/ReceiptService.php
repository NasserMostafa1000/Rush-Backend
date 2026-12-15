<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\Order;
use App\Data\Models\User;

class ReceiptService
{
    public function __construct(private readonly OrderService $orders)
    {
    }

    /**
     * @return array{receipt: array}
     */
    public function forUser(User $user, string $orderId): array
    {
        $order = Order::query()
            ->with(['service', 'status', 'payments', 'details', 'promoCode', 'driver'])
            ->where('id', strtoupper($orderId))
            ->where('user_id', $user->id)
            ->first();

        if (! $order) {
            throw ApiException::make('not_found', 'Order not found.', 404);
        }

        $presented = $this->orders->present($order);
        $payment = $presented['payment'] ?? null;

        return [
            'receipt' => [
                'receipt_number' => 'RCP-'.$order->id,
                'order_id' => $order->id,
                'issued_at' => now('UTC')->toIso8601String(),
                'customer' => [
                    'name' => $user->name,
                    'phone' => $user->phone,
                    'email' => $user->email,
                ],
                'service' => $presented['service_name'] ?? null,
                'status' => $presented['status'] ?? null,
                'payment_method' => $order->payment_method,
                'transaction_id' => is_array($payment) ? ($payment['transaction_id'] ?? null) : null,
                'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
                'subtotal' => $presented['subtotal'] ?? null,
                'discount_amount' => $presented['discount_amount'] ?? null,
                'loyalty_discount_amount' => $presented['loyalty_discount_amount'] ?? null,
                'tip_amount' => $presented['tip_amount'] ?? null,
                'total' => $presented['total'] ?? null,
                'promo_code' => $presented['promo_code'] ?? null,
                'details' => $presented['details'] ?? [],
                'download' => [
                    'format' => 'html',
                    'url' => self::signedUrl($order->id, (string) ($user->preferred_language ?: app()->getLocale())),
                ],
            ],
        ];
    }

    /** Public link that works in any browser for 7 days, no login needed. */
    public static function signedUrl(string $orderId, string $lang): string
    {
        // Signed without the host: behind the proxy the scheme can differ.
        return url(\Illuminate\Support\Facades\URL::temporarySignedRoute(
            'receipt.show',
            now()->addDays(7),
            ['order' => $orderId, 'lang' => in_array($lang, ['ar', 'en'], true) ? $lang : 'en'],
            false,
        ));
    }

    public function htmlForUser(User $user, string $orderId): string
    {
        $exists = Order::query()->where('id', strtoupper($orderId))->where('user_id', $user->id)->exists();
        if (! $exists) {
            throw ApiException::make('not_found', 'Order not found.', 404);
        }

        return $this->html(strtoupper($orderId), (string) ($user->preferred_language ?: app()->getLocale()));
    }

    /** Printable receipt in the reader's language: who pays, paid or not, every charge. */
    public function html(string $orderId, string $lang): string
    {
        $lang = in_array($lang, ['ar', 'en'], true) ? $lang : 'en';
        $order = Order::query()
            ->with(['service', 'payments', 'details', 'promoCode', 'driver', 'user'])
            ->findOrFail($orderId);

        $previous = app()->getLocale();
        app()->setLocale($lang);
        try {
            return view('receipt', ['r' => $this->viewData($order, $lang)])->render();
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Order $order, string $lang): array
    {
        $tz = 'Asia/Dubai';
        $date = fn ($d) => $d?->copy()->timezone($tz)->format('Y-m-d H:i');
        $payment = $order->payments->sortByDesc('id')->first();
        $status = \App\Data\Models\OrderStatus::codeFromId((int) $order->status_id);
        $method = (string) $order->payment_method;

        $pay = match (true) {
            $payment?->status === 'refunded' => 'refunded',
            $payment?->status === 'paid' => 'paid',
            $status === 'cancelled' => 'cancelled',
            $method === 'cash' && $status === 'delivered' => 'collected',
            $method === 'cash' => 'due',
            default => 'pending',
        };

        $b = is_array($order->pricing_breakdown) ? $order->pricing_breakdown : [];
        $charges = array_filter([
            'base_fee' => (float) ($b['base_fee'] ?? 0),
            'distance_fee' => (float) ($order->distance_fee ?? $b['distance_fee'] ?? 0),
            'vehicle_fee' => (float) ($order->vehicle_fee ?? $b['vehicle_fee'] ?? 0),
            'app_commission' => (float) ($order->app_commission ?? $b['app_commission'] ?? 0),
            'location_change_fee' => (float) ($order->location_change_fee ?? 0),
            'return_fee' => (float) ($order->return_distance_fee ?? 0),
            'cancellation_fee' => (float) ($order->cancellation_fee_total ?? 0),
        ], fn ($v) => $v > 0);

        $logoPath = public_path('images/rush-logo.png');

        return [
            'lang' => $lang,
            'logo' => is_file($logoPath) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath)) : null,
            'receipt_number' => 'RCP-'.$order->id,
            'order_id' => $order->id,
            'issued_at' => $date(now()),
            'ordered_at' => $date($order->ordered_at ?? $order->created_at),
            'delivered_at' => $date($order->delivered_at),
            'service' => (string) ($order->service?->service_name ?? '-'),
            'status' => __('receipt.statuses.'.$status),
            'customer' => trim(($order->user?->name ?? '').' '.($order->user?->phone ?? '')),
            'driver' => $order->driver?->name,
            'method' => __('receipt.methods.'.($method === 'card' ? 'card' : 'cash')),
            'payer' => __('receipt.payers.'.($order->payer === 'receiver' ? 'receiver' : 'sender')),
            'pay_status' => __('receipt.pay_status.'.$pay),
            'pay_class' => match ($pay) {
                'paid', 'collected' => 'ok',
                'refunded', 'cancelled' => 'bad',
                default => 'warn',
            },
            'paid_at' => $date($payment?->paid_at),
            'transaction' => $payment?->transaction_id,
            'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
            'distance' => $order->distance_km !== null ? number_format((float) $order->distance_km, 1) : null,
            'stops' => $order->details->map(fn ($d) => [
                'pickup' => trim(implode(' · ', array_filter([$d->pickup_address, $d->pickup_building_name, $d->pickup_apartment_number]))),
                'dropoff' => trim(implode(' · ', array_filter([$d->dropoff_address, $d->dropoff_building_name, $d->dropoff_apartment_number]))),
                'sender' => trim(implode(' · ', array_filter([$d->sender_name, $d->sender_phone]))),
                'receiver' => trim(implode(' · ', array_filter([$d->receiver_name, $d->receiver_phone]))),
                'package' => $d->inside_the_package ?: $d->package_size,
                'collect' => (float) ($d->collect_amount ?? 0),
            ])->values()->all(),
            'charges' => $charges,
            'subtotal' => (float) $order->subtotal,
            'discount' => (float) $order->discount_amount,
            'promo' => $order->promoCode?->code,
            'loyalty' => (float) $order->loyalty_discount_amount,
            'tip' => (float) $order->tip_amount,
            'total' => (float) $order->total,
        ];
    }
}
