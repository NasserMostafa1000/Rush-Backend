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

    // Legacy R2 keys kept for older .env files; uploads now use local media disk.
    'r2' => [
        'root' => env('R2_ROOT', env('MEDIA_ROOT', 'rush')),
        'public_url' => env('R2_PUBLIC_URL', env('MEDIA_PUBLIC_URL')),
        'fake' => (bool) env('R2_FAKE', env('MEDIA_FAKE', env('APP_ENV') === 'testing')),
    ],

    // Local server media: storage/app/public/{root}/{folder}/… served at /storage/…
    'media' => [
        'disk' => env('MEDIA_DISK', 'public'),
        'root' => env('MEDIA_ROOT', env('R2_ROOT', 'rush')),
        'public_url' => env('MEDIA_PUBLIC_URL', rtrim((string) env('APP_URL', ''), '/').'/storage'),
        'fake' => (bool) env('MEDIA_FAKE', env('R2_FAKE', env('APP_ENV') === 'testing')),
    ],

    'fcm' => [
        // Legacy key kept for backwards-compatible env files; HTTP v1 uses the service account.
        'server_key' => env('FCM_SERVER_KEY'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'credentials' => env('FIREBASE_CREDENTIALS', 'storage/app/firebase/service-account.json'),
        'fake' => (bool) env('FCM_FAKE', true),
        // HTTPS image for rich push artwork (logo). Defaults to public Rush logo.
        'notification_image' => env(
            'FCM_NOTIFICATION_IMAGE',
            rtrim((string) env('APP_URL', ''), '/').'/images/rush-logo.png'
        ),
        'app_name' => env('FCM_APP_NAME', env('APP_NAME', 'Rush')),
    ],

    'google_routes' => [
        'key' => env('GOOGLE_ROUTES_SERVER_KEY', ''),
    ],

    // Where the apps reach Reverb from outside. Behind nginx (/app/ on 443)
    // this differs from REVERB_PORT/REVERB_SCHEME, which the server uses.
    'reverb_client' => [
        'port' => env('REVERB_CLIENT_PORT'),
        'scheme' => env('REVERB_CLIENT_SCHEME'),
    ],

];
