<?php

namespace App\Business\Services;

use App\Business\Services\Concerns\AuthenticatesWithFcm;
use App\Data\Models\User;
use App\Data\Models\UserDeviceToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends push notifications via Firebase Cloud Messaging HTTP v1.
 * When FCM_FAKE=true (default in local/testing), payloads are logged only.
 */
class FcmPushService
{
    use AuthenticatesWithFcm;

    public function isFake(): bool
    {
        return (bool) config('services.fcm.fake', true);
    }

    /**
     * @param  array{
     *   title: string,
     *   body: string,
     *   data?: array<string, mixed>|null,
     *   channel_id?: string|null,
     *   app_name?: string|null,
     *   tag?: string|null,
     *   silent?: bool
     * }  $message
     * @return array{sent: int, fake: bool}
     */
    public function sendToUser(User $user, array $message): array
    {
        if (! $user->push_notifications_enabled) {
            Log::info('FCM skip: push disabled', ['user_id' => $user->id]);

            return ['sent' => 0, 'fake' => $this->isFake(), 'skipped' => 'push_disabled'];
        }

        $tokens = UserDeviceToken::query()
            ->where('user_id', $user->id)
            ->pluck('token')
            ->filter()
            ->values()
            ->all();

        if ($tokens === []) {
            Log::info('FCM skip: no device tokens', ['user_id' => $user->id]);

            return ['sent' => 0, 'fake' => $this->isFake(), 'skipped' => 'no_tokens'];
        }

        $appName = trim((string) ($message['app_name'] ?? config('services.fcm.app_name', 'Rush'))) ?: 'Rush';
        $title = trim((string) $message['title']);
        $body = trim((string) $message['body']);
        // System tray already shows the installed app name + launcher icon; keep content title clean.
        $displayTitle = $title !== '' ? $title : $appName;
        $channelId = trim((string) ($message['channel_id'] ?? 'rush_alerts')) ?: 'rush_alerts';
        $imageUrl = $this->notificationImageUrl();

        if ($this->isFake()) {
            Log::info('FCM_FAKE push', [
                'user_id' => $user->id,
                'tokens' => count($tokens),
                'title' => $displayTitle,
                'body' => $body,
                'channel_id' => $channelId,
                'app_name' => $appName,
                'image' => $imageUrl !== '' ? $imageUrl : null,
                'data' => $message['data'] ?? null,
            ]);

            return ['sent' => count($tokens), 'fake' => true];
        }

        try {
            $accessToken = $this->accessToken();
            $projectId = $this->projectId();
        } catch (Throwable $e) {
            Log::warning('FCM credentials unavailable; push skipped', [
                'error' => $e->getMessage(),
            ]);

            return ['sent' => 0, 'fake' => false];
        }

        $notification = [
            'title' => $displayTitle,
            'body' => $body,
        ];
        if ($imageUrl !== '') {
            $notification['image'] = $imageUrl;
        }

        $sent = 0;
        foreach ($tokens as $token) {
            $androidNotification = [
                'channel_id' => $channelId,
                'sound' => 'default',
                'color' => '#6B9608',
                'notification_priority' => 'PRIORITY_HIGH',
                'default_vibrate_timings' => true,
                'visibility' => 'PUBLIC',
                'tag' => $message['tag'] ?? 'rush',
            ];
            if ($imageUrl !== '') {
                $androidNotification['image'] = $imageUrl;
            }

            $messageBody = [
                'token' => $token,
                'notification' => $notification,
                'data' => $this->stringifyData(array_merge($message['data'] ?? [], [
                    'app_name' => $appName,
                    'title' => $displayTitle,
                    'body' => $body,
                ])),
                'android' => [
                    'priority' => 'high',
                    'notification' => $androidNotification,
                ],
                'apns' => [
                    'headers' => [
                        'apns-priority' => '10',
                    ],
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                            'badge' => 1,
                            'mutable-content' => 1,
                        ],
                    ],
                ],
            ];
            if ($imageUrl !== '') {
                $messageBody['apns']['fcm_options'] = [
                    'image' => $imageUrl,
                ];
            }

            if ($message['silent'] ?? false) {
                // Data only: the app handles it without showing anything.
                $messageBody = [
                    'token' => $token,
                    'data' => $this->stringifyData($message['data'] ?? []),
                    'android' => ['priority' => 'high'],
                    'apns' => [
                        'headers' => ['apns-priority' => '5', 'apns-push-type' => 'background'],
                        'payload' => ['aps' => ['content-available' => 1]],
                    ],
                ];
            }

            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->post(
                    "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send",
                    ['message' => $messageBody],
                );

            $tokenHint = substr((string) $token, 0, 12).'…'.substr((string) $token, -8);

            if ($response->successful()) {
                $sent++;
                Log::info('FCM send ok', [
                    'user_id' => $user->id,
                    'token' => $tokenHint,
                    'name' => data_get($response->json(), 'name'),
                    'title' => $displayTitle,
                ]);
                UserDeviceToken::query()
                    ->where('user_id', $user->id)
                    ->where('token', $token)
                    ->update(['last_used_at' => now('UTC')]);
            } else {
                $json = $response->json();
                $errorCode = data_get($json, 'error.details.0.errorCode')
                    ?? data_get($json, 'error.status');
                $errorStatus = data_get($json, 'error.status');
                $errorMessage = data_get($json, 'error.message');

                Log::warning('FCM send failed', [
                    'user_id' => $user->id,
                    'token' => $tokenHint,
                    'http_status' => $response->status(),
                    'error_code' => $errorCode,
                    'error_status' => $errorStatus,
                    'error_message' => $errorMessage,
                    'body' => $response->body(),
                    'project_id' => $projectId,
                ]);

                // Drop tokens that FCM reports as permanently invalid.
                if (in_array($errorCode, ['UNREGISTERED', 'INVALID_ARGUMENT', 'NOT_FOUND'], true)) {
                    UserDeviceToken::query()
                        ->where('user_id', $user->id)
                        ->where('token', $token)
                        ->delete();
                    Log::info('FCM dropped invalid token', [
                        'user_id' => $user->id,
                        'token' => $tokenHint,
                        'error_code' => $errorCode,
                    ]);
                }
            }
        }

        Log::info('FCM sendToUser done', [
            'user_id' => $user->id,
            'tokens' => count($tokens),
            'sent' => $sent,
            'failed' => count($tokens) - $sent,
        ]);

        return ['sent' => $sent, 'fake' => false];
    }

    private function notificationImageUrl(): string
    {
        $configured = trim((string) config('services.fcm.notification_image', ''));
        if ($configured !== '' && preg_match('#^https?://#i', $configured) === 1) {
            // FCM image URLs should be reachable publicly; prefer https when available.
            return $configured;
        }

        $fallback = rtrim((string) config('app.url', ''), '/').'/images/rush-logo.png';
        if (preg_match('#^https?://#i', $fallback) === 1) {
            return $fallback;
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[(string) $key] = is_scalar($value) || $value === null
                ? (string) $value
                : json_encode($value);
        }

        return $out;
    }
}
