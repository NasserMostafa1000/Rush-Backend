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
                    'url' => url('/api/v1/orders/'.$order->id.'/receipt.html'),
                ],
            ],
        ];
    }

    public function htmlForUser(User $user, string $orderId): string
    {
        $payload = $this->forUser($user, $orderId)['receipt'];
        $lines = [];
        $lines[] = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$payload['receipt_number'].'</title>';
        $lines[] = '<style>body{font-family:Arial,sans-serif;padding:24px;color:#111}h1{margin:0 0 8px}.muted{color:#666}table{width:100%;border-collapse:collapse;margin-top:16px}td,th{border-bottom:1px solid #eee;padding:8px;text-align:left}</style></head><body>';
        $lines[] = '<h1>Rush Receipt</h1>';
        $lines[] = '<p class="muted">'.$payload['receipt_number'].' · '.$payload['issued_at'].'</p>';
        $lines[] = '<p><strong>Order:</strong> '.$payload['order_id'].'<br><strong>Service:</strong> '.e((string) $payload['service']).'<br><strong>Status:</strong> '.e((string) $payload['status']).'</p>';
        $lines[] = '<p><strong>Customer:</strong> '.e((string) ($payload['customer']['name'] ?? '')).' · '.e((string) ($payload['customer']['phone'] ?? '')).'</p>';
        $lines[] = '<table><tr><th>Item</th><th>Amount</th></tr>';
        $lines[] = '<tr><td>Subtotal</td><td>'.$payload['subtotal'].' '.$payload['currency'].'</td></tr>';
        $lines[] = '<tr><td>Discount</td><td>'.$payload['discount_amount'].' '.$payload['currency'].'</td></tr>';
        $lines[] = '<tr><td>Loyalty discount</td><td>'.$payload['loyalty_discount_amount'].' '.$payload['currency'].'</td></tr>';
        $lines[] = '<tr><td>Tip</td><td>'.$payload['tip_amount'].' '.$payload['currency'].'</td></tr>';
        $lines[] = '<tr><td><strong>Total</strong></td><td><strong>'.$payload['total'].' '.$payload['currency'].'</strong></td></tr>';
        $lines[] = '</table>';
        if (! empty($payload['transaction_id'])) {
            $lines[] = '<p><strong>Transaction:</strong> '.e((string) $payload['transaction_id']).'</p>';
        }
        $lines[] = '</body></html>';

        return implode("\n", $lines);
    }
}
