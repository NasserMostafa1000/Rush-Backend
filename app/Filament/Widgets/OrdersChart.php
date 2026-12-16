<?php

namespace App\Filament\Widgets;

use App\Data\Models\Order;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

class OrdersChart extends ChartWidget
{
    protected static ?int $sort = 4;

    protected static ?string $maxHeight = '260px';

    public function getHeading(): ?string
    {
        return __('admin.dashboard.orders_last_14');
    }

    protected function getData(): array
    {
        $start = Carbon::now('UTC')->subDays(13)->startOfDay();
        $rows = Order::query()
            ->where('ordered_at', '>=', $start)
            ->selectRaw('DATE(ordered_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderBy('day')
            ->pluck('total', 'day');

        $labels = [];
        $data = [];
        for ($i = 0; $i < 14; $i++) {
            $day = $start->copy()->addDays($i)->toDateString();
            $labels[] = $day;
            $data[] = (int) ($rows[$day] ?? 0);
        }

        return [
            'datasets' => [
                [
                    'label' => __('admin.dashboard.chart_orders'),
                    'data' => $data,
                    'borderColor' => '#6B9608',
                    'backgroundColor' => 'rgba(107, 150, 8, 0.2)',
                    'fill' => true,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }
}
