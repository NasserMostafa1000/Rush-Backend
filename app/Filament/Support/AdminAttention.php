<?php

namespace App\Filament\Support;

use App\Data\Models\AccountRecoveryRequest;
use App\Data\Models\DriverPayoutRequest;
use App\Data\Models\DriverProfile;
use App\Data\Models\SupportTicket;

/**
 * Items waiting for an admin, per dashboard section. Drives the bell count and
 * the badges next to the sidebar items (refreshed live by attention.js).
 */
final class AdminAttention
{
    /** @return list<array{key: string, path: string, count: int, label: string}> */
    public static function items(): array
    {
        $items = [
            [
                'key' => 'support',
                'path' => '/admin/support-tickets',
                'count' => SupportTicket::query()->where('status', SupportTicket::STATUS_OPEN)->count(),
                'label' => __('admin.attention.support'),
            ],
            [
                'key' => 'drivers',
                'path' => '/admin/drivers',
                'count' => DriverProfile::query()
                    ->where(fn ($q) => $q->where('verification_status', DriverProfile::STATUS_UNDER_REVIEW)
                        ->orWhereNotNull('pending_changes'))
                    ->count(),
                'label' => __('admin.attention.drivers'),
            ],
            [
                'key' => 'payouts',
                'path' => '/admin/payout-requests',
                'count' => DriverPayoutRequest::query()->where('status', DriverPayoutRequest::STATUS_PENDING)->count(),
                'label' => __('admin.attention.payouts'),
            ],
            [
                'key' => 'recoveries',
                'path' => '/admin/account-recoveries',
                'count' => AccountRecoveryRequest::query()->where('status', 'pending')->count(),
                'label' => __('admin.attention.recoveries'),
            ],
        ];

        return $items;
    }
}
