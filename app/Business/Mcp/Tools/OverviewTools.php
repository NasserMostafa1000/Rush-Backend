<?php

namespace App\Business\Mcp\Tools;

use App\Data\Models\DriverPayoutRequest;
use App\Data\Models\DriverProfile;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\SupportTicket;
use App\Data\Models\User;
use App\Data\Models\UserRole;

final class OverviewTools extends ToolGroup
{
    public const STATUS_NAMES = [
        OrderStatus::PENDING_PAYMENT => 'pending_payment',
        OrderStatus::CONFIRMED => 'confirmed',
        OrderStatus::DRIVER_ASSIGNED => 'driver_assigned',
        OrderStatus::PICKED_UP => 'picked_up',
        OrderStatus::DELIVERED => 'delivered',
        OrderStatus::CANCELLED => 'cancelled',
        OrderStatus::AWAITING_CASH => 'awaiting_cash',
        OrderStatus::AWAITING_DRIVER => 'awaiting_driver',
    ];

    public function tools(): array
    {
        return [
            self::tool(
                'dashboard_overview',
                'Rush dashboard summary: orders by status, today and this month, delivered revenue in AED, drivers by verification status and online now, customers and stores, open support tickets and pending payouts. Use it first for any "how are we doing" question.',
                [], [], true,
                fn (array $args, User $admin): array => $this->overview(),
            ),
        ];
    }

    private function overview(): array
    {
        $byStatus = Order::query()->selectRaw('status_id, COUNT(*) as n')->groupBy('status_id')->pluck('n', 'status_id');
        $delivered = Order::query()->where('status_id', OrderStatus::DELIVERED);
        $todayStart = now('Asia/Dubai')->startOfDay()->utc();
        $monthStart = now('Asia/Dubai')->startOfMonth()->utc();

        return [
            'currency' => 'AED',
            'orders' => [
                'total' => (int) $byStatus->sum(),
                'by_status' => collect(self::STATUS_NAMES)->mapWithKeys(fn ($name, $id) => [$name => (int) ($byStatus[$id] ?? 0)])->all(),
                'today' => Order::query()->where('ordered_at', '>=', $todayStart)->count(),
                'this_month' => Order::query()->where('ordered_at', '>=', $monthStart)->count(),
            ],
            'revenue' => [
                'delivered_total' => round((float) (clone $delivered)->sum('total'), 2),
                'delivered_today' => round((float) (clone $delivered)->where('delivered_at', '>=', $todayStart)->sum('total'), 2),
                'delivered_this_month' => round((float) (clone $delivered)->where('delivered_at', '>=', $monthStart)->sum('total'), 2),
            ],
            'drivers' => [
                'by_status' => DriverProfile::query()->selectRaw('verification_status, COUNT(*) as n')
                    ->groupBy('verification_status')->pluck('n', 'verification_status')->map(fn ($n) => (int) $n)->all(),
                'online_now' => DriverProfile::query()->where('is_online', true)->count(),
            ],
            'customers' => User::query()->where('user_role_id', UserRole::PERSONAL)->count(),
            'stores' => User::query()->where('user_role_id', UserRole::STORE)->count(),
            'open_support_tickets' => SupportTicket::query()
                ->whereIn('status', [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_PROGRESS])->count(),
            'pending_payouts' => [
                'count' => DriverPayoutRequest::query()->where('status', DriverPayoutRequest::STATUS_PENDING)->count(),
                'amount' => round((float) DriverPayoutRequest::query()->where('status', DriverPayoutRequest::STATUS_PENDING)->sum('amount'), 2),
            ],
        ];
    }
}
