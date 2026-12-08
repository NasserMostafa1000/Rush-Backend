<?php

namespace App\Business\Mcp\Tools;

use App\Business\Presenters\OrderApiPresenter;
use App\Business\Services\OrderService;
use App\Data\Models\Order;
use App\Data\Models\User;
use Carbon\Carbon;

final class OrderTools extends ToolGroup
{
    public function __construct(private readonly OrderService $orders) {}

    public function tools(): array
    {
        $statuses = array_values(OverviewTools::STATUS_NAMES);

        return [
            self::tool(
                'list_orders',
                'Lists Rush delivery orders, newest first. Filter by status, by a customer or driver phone/name, or by date (YYYY-MM-DD, Dubai time).',
                [
                    'status' => self::str('Only orders in this status', $statuses),
                    'search' => self::str('Order id, or the customer or driver name or phone'),
                    'date' => self::str('Only orders placed on this day, YYYY-MM-DD'),
                    'limit' => self::int('How many orders (default 20)'),
                ],
                [], true,
                fn (array $args, User $admin): array => $this->list($args),
            ),
            self::tool(
                'get_order',
                'Full details of one order: customer, driver, stops (pickups and drop-offs with progress), prices, payment, timeline.',
                ['order_id' => self::str('The order id, e.g. RSH01J…')],
                ['order_id'], true,
                fn (array $args, User $admin): array => $this->orders->present($this->find((string) $args['order_id'])),
            ),
            self::tool(
                'cancel_order',
                'Cancels an order that has not been picked up yet, refunding a card payment to the customer. Needs a reason.',
                ['order_id' => self::str('The order id'), 'reason' => self::str('Why the order is cancelled (shown to the customer)')],
                ['order_id', 'reason'], false,
                fn (array $args, User $admin): array => $this->cancel((string) $args['order_id'], (string) $args['reason']),
                destructive: true,
            ),
        ];
    }

    private function list(array $args): array
    {
        $query = Order::query()->with(['user:id,name,phone', 'driver:id,name,phone'])->latest('ordered_at');
        $statusId = array_search($args['status'] ?? null, OverviewTools::STATUS_NAMES, true);
        if ($statusId !== false) {
            $query->where('status_id', $statusId);
        }
        if (filled($args['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $args['date'])) {
            $day = Carbon::parse((string) $args['date'], 'Asia/Dubai');
            $query->whereBetween('ordered_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()]);
        }
        if (filled($term = trim((string) ($args['search'] ?? '')))) {
            $like = '%'.$term.'%';
            $query->where(fn ($q) => $q->where('id', strtoupper($term))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('phone', 'like', $like))
                ->orWhereHas('driver', fn ($u) => $u->where('name', 'like', $like)->orWhere('phone', 'like', $like)));
        }

        return ['orders' => $query->limit(self::limit($args))->get()->map(fn (Order $o): array => [
            'order_id' => $o->id,
            'status' => OverviewTools::STATUS_NAMES[(int) $o->status_id] ?? (string) $o->status_id,
            'total_aed' => (float) $o->total,
            'payment_method' => $o->payment_method,
            'customer' => $o->user?->name.' '.$o->user?->phone,
            'driver' => $o->driver ? $o->driver->name.' '.$o->driver->phone : null,
            'ordered_at' => self::date($o->ordered_at),
            'delivered_at' => self::date($o->delivered_at),
        ])->all()];
    }

    private function cancel(string $orderId, string $reason): array
    {
        $order = $this->find($orderId);
        $result = $this->orders->cancel($order->user, $order->id, 'Rush support: '.$reason);

        return ['cancelled' => true, 'order_id' => $order->id, 'refund' => $result['refund'] ?? $result['order']['refund_status'] ?? null];
    }

    private function find(string $orderId): Order
    {
        $order = Order::query()->with(array_merge(OrderApiPresenter::RELATIONS, ['user']))->find(strtoupper(trim($orderId)));

        return $order ?? self::fail("Order {$orderId} was not found.");
    }
}
