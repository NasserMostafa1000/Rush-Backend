<?php

namespace App\Business\Services;

use App\Data\Models\User;
use App\Data\Models\UserDeviceToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends push notifications to registered device tokens.
 * When FCM_FAKE=true (default in local/testing), payloads are logged only.
 */
class FcmPushService
{
    public function isFake(): bool
    {
        return (bool) config('services.fcm.fake', true);
    }

    /**
     * @param  array{title: string, body: string, data?: array<string, mixed>|null}  $message
     * @return array{sent: int, fake: bool}
     */
    public function sendToUser(User $user, array $message): array
    {
        if (! $user->push_notifications_enabled) {
            return ['sent' => 0, 'fake' => $this->isFake()];
        }

        $tokens = UserDeviceToken::query()
            ->where('user_id', $user->id)
            ->pluck('token')
            ->filter()
            ->values()
            ->all();

        if ($tokens === []) {
            return ['sent' => 0, 'fake' => $this->isFake()];
        }

        if ($this->isFake()) {
            Log::info('FCM_FAKE push', [
                'user_id' => $user->id,
                'tokens' => count($tokens),
                'title' => $message['title'],
                'body' => $message['body'],
                'data' => $message['data'] ?? null,
            ]);

            return ['sent' => count($tokens), 'fake' => true];
        }

        $serverKey = (string) config('services.fcm.server_key');
        if ($serverKey === '') {
            Log::warning('FCM server key missing; push skipped');

            return ['sent' => 0, 'fake' => false];
        }

        $sent = 0;
        foreach ($tokens as $token) {
            $response = Http::withToken($serverKey)
                ->acceptJson()
                ->post('https://fcm.googleapis.com/fcm/send', [
                    'to' => $token,
                    'notification' => [
                        'title' => $message['title'],
                        'body' => $message['body'],
                    ],
                    'data' => $this->stringifyData($message['data'] ?? []),
                ]);

            if ($response->successful()) {
                $sent++;
                UserDeviceToken::query()
                    ->where('user_id', $user->id)
                    ->where('token', $token)
                    ->update(['last_used_at' => now('UTC')]);
            } else {
                Log::warning('FCM send failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }
        }

        return ['sent' => $sent, 'fake' => false];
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
