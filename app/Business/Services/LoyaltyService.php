<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Data\Models\AppSetting;
use App\Data\Models\User;

class LoyaltyService
{
    public function __construct(
        private readonly SmartCache $cache,
    ) {
    }

    public function info(): array
    {
        return $this->cache->remember(SmartCache::CATALOG_LOYALTY, function () {
            return [
                'aed_per_point' => AppSetting::floatValue('loyalty.aed_per_point', 0.10),
                'invite_reward_points' => AppSetting::intValue('loyalty.invite_reward_points', 50),
                'min_completed_orders_for_invite' => AppSetting::intValue('loyalty.min_completed_orders_for_invite', 3),
                'invites_per_reward' => max(1, AppSetting::intValue('loyalty.invites_per_reward', 3)),
            ];
        });
    }

    public function updateSettings(array $data): array
    {
        if (array_key_exists('aed_per_point', $data)) {
            AppSetting::setValue('loyalty.aed_per_point', (string) $data['aed_per_point']);
        }
        if (array_key_exists('invite_reward_points', $data)) {
            AppSetting::setValue('loyalty.invite_reward_points', (string) (int) $data['invite_reward_points']);
        }
        if (array_key_exists('min_completed_orders_for_invite', $data)) {
            AppSetting::setValue('loyalty.min_completed_orders_for_invite', (string) (int) $data['min_completed_orders_for_invite']);
        }

        if (isset($data['invites_per_reward'])) {
            AppSetting::setValue('loyalty.invites_per_reward', (string) (int) $data['invites_per_reward']);
        }

        $this->cache->forget(SmartCache::CATALOG_LOYALTY);

        return $this->info();
    }

    public function aedForPoints(int $points): float
    {
        if ($points <= 0) {
            return 0.0;
        }

        return round($points * AppSetting::floatValue('loyalty.aed_per_point', 0.10), 2);
    }

    public function pointsForAed(float $aed): int
    {
        $rate = AppSetting::floatValue('loyalty.aed_per_point', 0.10);
        if ($rate <= 0) {
            return 0;
        }

        return (int) floor($aed / $rate);
    }

    public function redeem(User $user, int $points, float $subtotalAfterPromo): array
    {
        $points = max(0, $points);
        if ($points === 0) {
            return ['points' => 0, 'discount' => 0.0];
        }

        if ($points > (int) $user->loyalty_points) {
            $points = (int) $user->loyalty_points;
        }

        $discount = min($this->aedForPoints($points), max(0.0, $subtotalAfterPromo));
        $points = $this->pointsForAed($discount);

        return ['points' => $points, 'discount' => $discount];
    }
}
