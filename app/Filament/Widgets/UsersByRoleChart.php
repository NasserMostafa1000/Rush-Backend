<?php

namespace App\Filament\Widgets;

use App\Data\Models\User;
use App\Data\Models\UserRole;
use Filament\Widgets\ChartWidget;

class UsersByRoleChart extends ChartWidget
{
    protected static ?int $sort = 5;

    protected static ?string $maxHeight = '260px';

    public function getHeading(): ?string
    {
        return __('admin.dashboard.users_by_role');
    }

    protected function getData(): array
    {
        $counts = User::query()
            ->selectRaw('user_role_id, COUNT(*) as total')
            ->groupBy('user_role_id')
            ->pluck('total', 'user_role_id');

        return [
            'datasets' => [
                [
                    'label' => __('admin.dashboard.chart_users'),
                    'data' => [
                        (int) ($counts[UserRole::PERSONAL] ?? 0),
                        (int) ($counts[UserRole::STORE] ?? 0),
                        (int) ($counts[UserRole::DRIVER] ?? 0),
                        (int) ($counts[UserRole::ADMIN] ?? 0),
                    ],
                    'backgroundColor' => ['#84CC16', '#F59E0B', '#16A34A', '#DC2626'],
                ],
            ],
            'labels' => [
                __('admin.dashboard.role_customers'),
                __('admin.dashboard.role_stores'),
                __('admin.dashboard.role_drivers'),
                __('admin.dashboard.role_admins'),
            ],
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }
}
