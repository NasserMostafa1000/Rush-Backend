<?php

namespace App\Filament\Widgets;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;

class ProfitChart extends ChartWidget
{
    protected static ?int $sort = 3;

    protected static ?string $maxHeight = '260px';

    public function getHeading(): ?string
    {
        return __('admin.dashboard.profit_last_14');
    }

    protected function getData(): array
    {
        $start = Carbon::now('UTC')->subDays(13)->startOfDay();
        $rows = Order::query()
            ->where('status_id', OrderStatus::DELIVERED)
            ->whereRaw('COALESCE(delivered_at, ordered_at) >= ?', [$start])
            ->selectRaw('DATE(COALESCE(delivered_at, ordered_at)) as day, SUM(COALESCE(app_commission,0) + COALESCE(rush_fee,0) - COALESCE(discount_amount,0) - COALESCE(loyalty_discount_amount,0)) as net')
            ->groupBy('day')
            ->pluck('net', 'day');

        $labels = [];
        $data = [];
        for ($i = 0; $i < 14; $i++) {
            $day = $start->copy()->addDays($i)->toDateString();
            $labels[] = $day;
            $data[] = round((float) ($rows[$day] ?? 0), 2);
        }

        return [
            'datasets' => [[
                'label' => __('admin.dashboard.chart_profit'),
                'data' => $data,
                'backgroundColor' => '#6B9608',
                'borderRadius' => 6,
            ]],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
