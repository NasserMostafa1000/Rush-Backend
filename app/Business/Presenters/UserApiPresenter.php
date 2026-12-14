<?php

namespace App\Business\Presenters;

use App\Business\Services\CloudflareR2Service;
use App\Business\Services\DriverService;
use App\Business\Services\LocationService;
use App\Business\Services\LoyaltyService;
use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Data\Models\User;

/**
 * Frozen Flutter/mobile JSON shape for authenticated users.
 *
 * Keep field names/types stable (`id` = public_id, money/loyalty strings, etc.).
 */
class UserApiPresenter
{
    public function __construct(
        private readonly CloudflareR2Service $r2,
        private readonly LoyaltyService $loyalty,
        private readonly DriverService $drivers,
        private readonly LocationService $locations,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function present(User $user): array
    {
        $user->loadMissing(['role', 'osProvider']);

        $counts = Order::query()
            ->where('user_id', $user->id)
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw(
                'SUM(CASE WHEN status_id = ? THEN 1 ELSE 0 END) as completed_orders_count',
                [OrderStatus::DELIVERED],
            )
            ->first();

        $ordersCount = (int) ($counts?->orders_count ?? 0);
        $completedOrders = (int) ($counts?->completed_orders_count ?? 0);
        $photoPath = $user->profile_image_path;
        if ($user->isDriver()) {
            $user->loadMissing('driverProfile');
            $photoPath = $user->driverProfile?->personal_photo_path ?: $photoPath;
        }

        return [
            'id' => $user->public_id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_role_id' => (int) $user->user_role_id,
            'user_type' => $user->userTypeCode(),
            'preferred_language' => $user->preferred_language ?: 'en',
            'os_provider_id' => (int) $user->os_provider_id,
            'auth_provider' => $user->authProviderCode(),
            'google_linked' => filled($user->google_id),
            'apple_linked' => filled($user->apple_id),
            'invite_code' => $user->invite_code,
            'loyalty_points' => (int) $user->loyalty_points,
            'wallet_balance' => number_format((float) (\App\Data\Models\DriverWallet::query()->where('user_id', $user->id)->value('balance') ?? 0), 2, '.', ''),
            'loyalty' => array_merge($this->loyalty->info(), [
                'balance' => (int) $user->loyalty_points,
                'balance_aed_value' => (string) $this->loyalty->aedForPoints((int) $user->loyalty_points),
            ]),
            'orders_count' => $ordersCount,
            'completed_orders_count' => $completedOrders,
            'license_number' => $user->license_number,
            'license_image_path' => $user->license_image_path,
            'license_image_url' => $this->r2->url($user->license_image_path),
            'profile_image_path' => $photoPath,
            'profile_image_url' => $this->r2->url($photoPath),
            'push_notifications_enabled' => (bool) $user->push_notifications_enabled,
            'has_password' => filled($user->password),
            'terms_accepted_at' => optional($user->terms_accepted_at)?->toIso8601String(),
            'location' => $this->locations->present($user),
            'driver' => $user->isDriver() ? $this->drivers->present($user) : null,
            'created_at' => optional($user->created_at)?->toIso8601String(),
            'last_login_at' => optional($user->last_login_at)?->toIso8601String(),
        ];
    }
}
