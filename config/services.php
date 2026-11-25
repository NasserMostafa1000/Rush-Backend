<?php

return [

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'currency' => env('STRIPE_CURRENCY', 'aed'),
        'fake' => (bool) env('STRIPE_FAKE', env('APP_ENV') === 'testing'),
    ],

    'r2' => [
        'root' => env('R2_ROOT', 'rush'),
        'public_url' => env('R2_PUBLIC_URL'),
        'fake' => (bool) env('R2_FAKE', env('APP_ENV') === 'testing'),
    ],

    'fcm' => [
        'server_key' => env('FCM_SERVER_KEY'),
        'fake' => (bool) env('FCM_FAKE', true),
    ],

];
