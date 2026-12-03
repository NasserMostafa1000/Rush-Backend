<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Smart in-memory + store cache
    |--------------------------------------------------------------------------
    | Process memory for hot hits; Laravel CACHE_STORE for cross-worker sharing.
    | Prefer CACHE_STORE=redis|apc in production for true shared memory.
    */
    'cache' => [
        'enabled' => (bool) env('RUSH_CACHE_ENABLED', true),
        'ttl' => (int) env('RUSH_CACHE_TTL', 300),
    ],

    'auth' => [
        // When true, non-test Google/Apple tokens are accepted as opaque hashes (local only).
        'allow_unsigned_social_tokens' => (bool) env('RUSH_ALLOW_UNSIGNED_SOCIAL_TOKENS', env('APP_ENV') !== 'production'),
        // Comma-separated Google OAuth client IDs. Empty accepts any token Google verifies.
        'google_client_ids' => env('GOOGLE_CLIENT_IDS', ''),

        // Require OTP in `token` for phone register/login.
        'phone_otp_required' => (bool) env('RUSH_PHONE_OTP_REQUIRED', false),

        // Demo OTP accepted when phone_otp_required=true (also last-2-digits×2 works).
        // Mobile demo OTP UI uses 123456; keep backend demo in sync when OTP is enabled.
        'phone_otp_demo' => env('RUSH_PHONE_OTP_DEMO', '123456'),

        // Store registration license upload. Mobile JSON register does not send a file yet,
        // so keep this false unless you enforce multipart license uploads.
        'store_license_required' => (bool) env('RUSH_STORE_LICENSE_REQUIRED', false),
    ],
];
