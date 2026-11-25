<?php

$src = __DIR__.'/../lang/ar/fromcdn.json';
$json = json_decode(file_get_contents($src), true);
if (! is_array($json)) {
    fwrite(STDERR, "Invalid JSON\n");
    exit(1);
}

$out = [];

foreach ($json as $key => $value) {
    if (! is_string($value)) {
        continue;
    }

    // Skip auth/passwords-like keys that aren't validation rules.
    if (in_array($key, ['failed', 'password', 'throttle', 'reset', 'sent', 'throttled', 'token', 'user', 'next', 'previous'], true)
        && ! str_contains($key, '.')) {
        // "failed" and "password" appear in auth; keep only if also used by validation.
        // Laravel validation uses "password" rule as string; auth uses failed separately.
    }

    if (str_starts_with($key, 'attributes.') || str_starts_with($key, 'custom.')) {
        continue;
    }

    if (str_contains($key, '.')) {
        [$rule, $type] = explode('.', $key, 2);
        if (isset($out[$rule]) && ! is_array($out[$rule])) {
            $out[$rule] = ['default' => $out[$rule]];
        }
        if (! isset($out[$rule]) || ! is_array($out[$rule])) {
            $out[$rule] = [];
        }
        $out[$rule][$type] = $value;
    } else {
        if (isset($out[$key]) && is_array($out[$key])) {
            $out[$key]['default'] = $value;
        } else {
            $out[$key] = $value;
        }
    }
}

$out['attributes'] = [
    'name' => 'الاسم',
    'email' => 'البريد الإلكتروني',
    'phone' => 'الهاتف',
    'password' => 'كلمة المرور',
    'code' => 'الكود',
    'type' => 'النوع',
    'value' => 'القيمة',
    'status' => 'الحالة',
    'amount' => 'المبلغ',
    'subject' => 'الموضوع',
    'description' => 'الوصف',
    'service_name' => 'اسم الخدمة',
    'standard_price' => 'السعر العادي',
    'rushing_time_price' => 'سعر المستعجل',
    'max_redemptions' => 'أقصى استخدامات',
    'starts_at' => 'يبدأ في',
    'expires_at' => 'ينتهي في',
    'is_active' => 'نشط',
    'preferred_language' => 'اللغة المفضّلة',
    'user_role_id' => 'الدور',
    'os_provider_id' => 'مزوّد الدخول',
    'verification_status' => 'حالة التحقق',
    'plate_number' => 'رقم اللوحة',
    'model' => 'الموديل',
    'color' => 'اللون',
    'service_transportation_id' => 'نوع المركبة',
    'aed_per_point' => 'درهم لكل نقطة',
    'invite_reward_points' => 'نقاط مكافأة الدعوة',
    'min_completed_orders_for_invite' => 'حد أدنى لطلبات الدعوة',
    'earnings_per_delivery' => 'أرباح التوصيلة',
    'offer_timeout_minutes' => 'مهلة عرض الطلب',
    'offer_renotify_minutes' => 'إعادة تنبيه العرض',
    'admin_note' => 'ملاحظة الأدمن',
    'data.aed_per_point' => 'درهم لكل نقطة',
    'data.invite_reward_points' => 'نقاط مكافأة الدعوة',
    'data.min_completed_orders_for_invite' => 'حد أدنى لطلبات الدعوة',
    'data.earnings_per_delivery' => 'أرباح التوصيلة',
    'data.offer_timeout_minutes' => 'مهلة عرض الطلب',
    'data.offer_renotify_minutes' => 'إعادة تنبيه العرض',
];

$export = var_export($out, true);
$php = "<?php\n\nreturn {$export};\n";
file_put_contents(__DIR__.'/../lang/ar/validation.php', $php);
echo 'Wrote lang/ar/validation.php ('.count($out)." keys)\n";
