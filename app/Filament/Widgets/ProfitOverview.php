<?php

namespace App\Filament\Widgets;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * App net profit on delivered orders:
 * commission + Rush In Minutes fees − promo and loyalty discounts.
 */
class ProfitOverview extends BaseWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public function getHeading(): ?string
    {
        return __('admin.dashboard.profit_heading');
    }

    /** @return array{net: float, commission: float, rush: float, discounts: float, orders: int} */
    public static function totals(?Carbon $from = null): array
    {
        $q = Order::query()->where('status_id', OrderStatus::DELIVERED)
            ->when($from, fn (Builder $b) => $b->where(fn (Builder $w) => $w
                ->where('delivered_at', '>=', $from)
                ->orWhere(fn (Builder $x) => $x->whereNull('delivered_at')->where('ordered_at', '>=', $from))));

        $row = $q->selectRaw('COUNT(*) as n, COALESCE(SUM(app_commission),0) as c, COALESCE(SUM(rush_fee),0) as r, COALESCE(SUM(discount_amount),0) + COALESCE(SUM(loyalty_discount_amount),0) as d')->first();
        $c = (float) $row->c;
        $r = (float) $row->r;
        $d = (float) $row->d;

        return ['net' => round($c + $r - $d, 2), 'commission' => $c, 'rush' => $r, 'discounts' => $d, 'orders' => (int) $row->n];
    }

    protected function getStats(): array
    {
        $now = Carbon::now('Asia/Dubai');
        $all = self::totals();
        $month = self::totals($now->copy()->startOfMonth()->utc());
        $today = self::totals($now->copy()->startOfDay()->utc());
        $aed = fn (float $v) => __('admin.dashboard.aed', ['v' => number_format($v, 2)]);

        return [
            Stat::make(__('admin.dashboard.profit_total'), $aed($all['net']))
                ->description(__('admin.dashboard.profit_breakdown', [
                    'commission' => number_format($all['commission'], 2),
                    'rush' => number_format($all['rush'], 2),
                    'discounts' => number_format($all['discounts'], 2),
                ]))
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
            Stat::make(__('admin.dashboard.profit_month'), $aed($month['net']))
                ->description(__('admin.dashboard.profit_orders', ['n' => $month['orders']]))
                ->descriptionIcon('heroicon-m-calendar-days')
                ->color('primary'),
            Stat::make(__('admin.dashboard.profit_today'), $aed($today['net']))
                ->description(__('admin.dashboard.profit_orders', ['n' => $today['orders']]))
                ->descriptionIcon('heroicon-m-clock')
                ->color('info'),
            Stat::make(__('admin.dashboard.profit_drivers'), $aed((float) Order::query()->where('status_id', OrderStatus::DELIVERED)->sum('driver_earning_amount')))
                ->description(__('admin.dashboard.profit_drivers_desc'))
                ->descriptionIcon('heroicon-m-truck')
                ->color('warning'),
        ];
    }
}
