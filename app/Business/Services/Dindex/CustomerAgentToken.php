<?php

namespace App\Business\Services\Dindex;

use App\Data\Models\User;

/**
 * A short-lived token that proves which app customer (personal or store) is
 * talking to the agent. D-INDEX passes it back to our MCP server in _meta.
 */
final class CustomerAgentToken
{
    public const PREFIX = 'rush-user-';

    public static function customerId(User $user): string
    {
        return self::PREFIX.$user->public_id;
    }

    public static function issue(User $user): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode([
            'c' => self::customerId($user),
            'u' => (int) $user->id,
            'exp' => now()->addMinutes(120)->timestamp,
        ])), '+/', '-_'), '=');

        return $payload.'.'.self::sign($payload);
    }

    public static function verify(?string $token, ?string $customerId): ?User
    {
        if (! is_string($token) || ! is_string($customerId) || ! str_contains($token, '.')) {
            return null;
        }
        [$payload, $signature] = explode('.', $token, 2);
        if (! hash_equals(self::sign($payload), $signature)) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        if (! is_array($data) || ($data['exp'] ?? 0) < time() || ($data['c'] ?? null) !== $customerId) {
            return null;
        }
        $user = User::query()->find((int) ($data['u'] ?? 0));

        return $user && self::customerId($user) === $customerId ? $user : null;
    }

    private static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, 'dindex-customer|'.config('app.key'));
    }
}
