<?php

namespace App\Filament\Widgets;

use App\Data\Models\DriverPayoutRequest;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\SupportTicket;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends BaseWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $customers = User::query()->where('user_role_id', UserRole::PERSONAL)->count();
        $stores = User::query()->where('user_role_id', UserRole::STORE)->count();
        $drivers = User::query()->where('user_role_id', UserRole::DRIVER)->count();
        $admins = User::query()->where('user_role_id', UserRole::ADMIN)->count();

        $ordersTotal = Order::query()->count();
        $ordersDelivered = Order::query()->where('status_id', OrderStatus::DELIVERED)->count();
        $ordersActive = Order::query()
            ->whereIn('status_id', [
                OrderStatus::PENDING_PAYMENT,
                OrderStatus::AWAITING_CASH,
                OrderStatus::CONFIRMED,
                OrderStatus::AWAITING_DRIVER,
                OrderStatus::DRIVER_ASSIGNED,
                OrderStatus::PICKED_UP,
            ])
            ->count();
        $ordersCancelled = Order::query()->where('status_id', OrderStatus::CANCELLED)->count();

        $revenue = (float) Order::query()
            ->where('status_id', OrderStatus::DELIVERED)
            ->sum('total');
        $tips = (float) Order::query()
            ->where('status_id', OrderStatus::DELIVERED)
            ->sum('tip_amount');
        $driverEarnings = (float) Order::query()
            ->where('status_id', OrderStatus::DELIVERED)
            ->sum('driver_earning_amount');

        $onlineDrivers = DriverProfile::query()
            ->where('is_online', true)
            ->whereDoesntHave('user.activeDriverOrders')
            ->where('verification_status', DriverProfile::STATUS_APPROVED)
            ->count();
        $pendingVerification = DriverProfile::query()
            ->where('verification_status', DriverProfile::STATUS_UNDER_REVIEW)
            ->count();
        $openTickets = SupportTicket::query()
            ->whereIn('status', [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_PROGRESS])
            ->count();
        $pendingPayouts = DriverPayoutRequest::query()
            ->where('status', DriverPayoutRequest::STATUS_PENDING)
            ->count();

        return [
            Stat::make(__('admin.dashboard.customers'), number_format($customers))
                ->description(__('admin.dashboard.customers_desc', [
                    'stores' => $stores,
                    'drivers' => $drivers,
                    'admins' => $admins,
                ]))
                ->descriptionIcon('heroicon-m-users')
                ->color('primary'),
            Stat::make(__('admin.dashboard.orders'), number_format($ordersTotal))
                ->description(__('admin.dashboard.orders_desc', [
                    'active' => $ordersActive,
                    'delivered' => $ordersDelivered,
                    'cancelled' => $ordersCancelled,
                ]))
                ->descriptionIcon('heroicon-m-truck')
                ->color('info'),
            Stat::make(__('admin.dashboard.revenue'), 'AED '.number_format($revenue, 2))
                ->description(__('admin.dashboard.revenue_desc', [
                    'tips' => number_format($tips, 2),
                    'driver_pay' => number_format($driverEarnings, 2),
                ]))
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('success'),
            Stat::make(__('admin.dashboard.drivers_online'), number_format($onlineDrivers))
                ->description(__('admin.dashboard.drivers_online_desc', [
                    'pending' => $pendingVerification,
                    'tickets' => $openTickets,
                    'payouts' => $pendingPayouts,
                ]))
                ->descriptionIcon('heroicon-m-signal')
                ->color($pendingVerification > 0 || $pendingPayouts > 0 ? 'warning' : 'success'),
        ];
    }
}
