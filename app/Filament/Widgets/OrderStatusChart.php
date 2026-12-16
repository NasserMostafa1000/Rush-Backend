<?php

namespace App\Filament\Widgets;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use Filament\Widgets\ChartWidget;

class OrderStatusChart extends ChartWidget
{
    protected static ?int $sort = 6;

    protected static ?string $maxHeight = '260px';

    public function getHeading(): ?string
    {
        return __('admin.dashboard.orders_by_status');
    }

    protected function getData(): array
    {
        $counts = Order::query()
            ->selectRaw('status_id, COUNT(*) as total')
            ->groupBy('status_id')
            ->pluck('total', 'status_id');

        $labels = [];
        $data = [];
        foreach ([
            OrderStatus::PENDING_PAYMENT => 'pending_payment',
            OrderStatus::AWAITING_CASH => 'awaiting_cash',
            OrderStatus::CONFIRMED => 'confirmed',
            OrderStatus::AWAITING_DRIVER => 'awaiting_driver',
            OrderStatus::DRIVER_ASSIGNED => 'driver_assigned',
            OrderStatus::PICKED_UP => 'picked_up',
            OrderStatus::DELIVERED => 'delivered',
            OrderStatus::CANCELLED => 'cancelled',
        ] as $id => $key) {
            $labels[] = __('admin.order_status.'.$key);
            $data[] = (int) ($counts[$id] ?? 0);
        }

        return [
            'datasets' => [
                [
                    'label' => __('admin.dashboard.chart_orders'),
                    'data' => $data,
                    'backgroundColor' => '#6B9608',
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
