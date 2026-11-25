<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\User;
use App\Data\Models\UserDeviceToken;

class DeviceTokenService
{
    /**
     * @param  array{token: string, platform?: ?string, device_name?: ?string}  $data
     * @return array{device_token: array<string, mixed>}
     */
    public function register(User $user, array $data): array
    {
        $token = trim((string) $data['token']);
        if ($token === '') {
            throw ApiException::make('token_required', 'token is required.', 422);
        }

        $platform = isset($data['platform']) ? strtolower((string) $data['platform']) : null;
        if ($platform !== null && ! in_array($platform, ['ios', 'android', 'web'], true)) {
            throw ApiException::make('platform_invalid', 'platform must be ios, android, or web.', 422);
        }

        // Same physical token can move between accounts — detach from others.
        UserDeviceToken::query()->where('token', $token)->where('user_id', '!=', $user->id)->delete();

        $row = UserDeviceToken::query()->updateOrCreate(
            ['user_id' => $user->id, 'token' => $token],
            [
                'platform' => $platform,
                'device_name' => $data['device_name'] ?? null,
                'last_used_at' => now('UTC'),
            ],
        );

        return [
            'device_token' => [
                'id' => $row->id,
                'token' => $row->token,
                'platform' => $row->platform,
                'device_name' => $row->device_name,
                'last_used_at' => $row->last_used_at?->utc()->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array{deleted: bool}
     */
    public function unregister(User $user, string $token): array
    {
        $deleted = UserDeviceToken::query()
            ->where('user_id', $user->id)
            ->where('token', $token)
            ->delete();

        return ['deleted' => $deleted > 0];
    }
}
