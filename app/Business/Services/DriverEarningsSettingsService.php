<?php

namespace App\Business\Services;

use App\Data\Models\AppSetting;

/**
 * Admin-configured flat earning paid to the driver per completed delivery.
 * Flutter / driver dashboard reads this; amount is snapshotted onto the order at delivery.
 */
class DriverEarningsSettingsService
{
    public const SETTING_KEY = 'driver.earnings_per_delivery';

    public function current(): array
    {
        $amount = AppSetting::floatValue(self::SETTING_KEY, 12.0);

        return [
            'earnings_per_delivery' => number_format($amount, 2, '.', ''),
            'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
        ];
    }

    public function amount(): float
    {
        return AppSetting::floatValue(self::SETTING_KEY, 12.0);
    }

    /**
     * @param  array{earnings_per_delivery?: mixed}  $data
     */
    public function update(array $data): array
    {
        if (array_key_exists('earnings_per_delivery', $data) && $data['earnings_per_delivery'] !== null) {
            $value = max(0, round((float) $data['earnings_per_delivery'], 2));
            AppSetting::setValue(self::SETTING_KEY, number_format($value, 2, '.', ''));
        }

        return $this->current();
    }
}
