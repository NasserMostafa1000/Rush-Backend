<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\OrdersChart;
use App\Filament\Widgets\OrderStatusChart;
use App\Filament\Widgets\StatsOverview;
use App\Filament\Widgets\UsersByRoleChart;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    protected static ?string $navigationIcon = 'heroicon-o-home';

    protected static ?int $navigationSort = -1;

    public static function getNavigationLabel(): string
    {
        return __('admin.nav.dashboard');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.overview');
    }

    public function getTitle(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.nav.dashboard');
    }

    public function getWidgets(): array
    {
        return [
            StatsOverview::class,
            \App\Filament\Widgets\ProfitOverview::class,
            \App\Filament\Widgets\ProfitChart::class,
            OrdersChart::class,
            UsersByRoleChart::class,
            OrderStatusChart::class,
        ];
    }

    public function getColumns(): int|string|array
    {
        return 2;
    }
}
