<?php

namespace App\Business\Support;

use App\Data\Models\AppSetting;

/**
 * Store links and version rules for the customer and driver apps.
 *
 * Below `min_version` the app blocks use until the user updates.
 * Below `latest_version` the app only suggests an update.
 */
class AppVersionSettings
{
    public const APPS = ['customer', 'driver'];

    public const FIELDS = ['latest_version', 'min_version', 'android_url', 'ios_url'];

    /** @return array{latest_version: ?string, min_version: ?string, android_url: ?string, ios_url: ?string} */
    public static function get(string $app): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = trim((string) AppSetting::getValue(self::key($app, $field), ''));
            $out[$field] = $value === '' ? null : $value;
        }

        return $out;
    }

    public static function save(string $app, array $values): void
    {
        foreach (self::FIELDS as $field) {
            $key = self::key($app, $field);
            AppSetting::setValue($key, trim((string) ($values[$field] ?? '')));
            \Illuminate\Support\Facades\Cache::forget('app_setting:'.$key);
        }
    }

    public static function key(string $app, string $field): string
    {
        return "app_version.{$app}.{$field}";
    }
}
