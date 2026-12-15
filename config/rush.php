<?php

return [
    'admin_ai_enabled' => (bool) env('RUSH_ADMIN_AI', false),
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
        // Accepts test: tokens and unverified Apple tokens. Always off in production.
        'allow_unsigned_social_tokens' => env('APP_ENV') !== 'production'
            && (bool) env('RUSH_ALLOW_UNSIGNED_SOCIAL_TOKENS', true),
        // Comma-separated Google OAuth client IDs. Required in production.
        'google_client_ids' => env('GOOGLE_CLIENT_IDS', ''),

        // Require a Firebase ID token in `token` for phone register/login. Always on in production.
        'phone_otp_required' => env('APP_ENV') === 'production'
            || (bool) env('RUSH_PHONE_OTP_REQUIRED', false),

        // Firebase project whose phone-auth ID tokens are accepted.
        'firebase_project_id' => env('FIREBASE_PROJECT_ID', 'rush-app-b639b'),

        // Fixed demo code for local work. Always off in production.
        'phone_otp_demo' => env('APP_ENV') === 'production' ? null : env('RUSH_PHONE_OTP_DEMO', '123456'),

        // Store registration license upload. Mobile JSON register does not send a file yet,
        // so keep this false unless you enforce multipart license uploads.
        // Drivers confirm each drop-off with the SMS code sent to the receiver's phone.
        'delivery_code_required' => env('APP_ENV') === 'production'
            || (bool) env('RUSH_DELIVERY_CODE_REQUIRED', false),

        'store_license_required' => (bool) env('RUSH_STORE_LICENSE_REQUIRED', false),
    ],
];
