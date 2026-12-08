<?php

namespace App\Business\Services\Dindex;

use App\Data\Models\User;

/**
 * A short-lived token that proves which dashboard admin is talking to the agent.
 * D-INDEX passes it back to our MCP server in _meta; it is never stored by D-INDEX.
 */
final class AdminAgentToken
{
    public static function customerId(User $admin): string
    {
        return 'rush-admin-'.$admin->public_id;
    }

    public static function issue(User $admin): string
    {
        $payload = self::encode(json_encode([
            'c' => self::customerId($admin),
            'u' => (int) $admin->id,
            'exp' => now()->addMinutes(max(5, (int) config('dindex.admin_token_ttl', 120)))->timestamp,
        ]));

        return $payload.'.'.self::sign($payload);
    }

    /** The admin this token belongs to, when it is genuine, unexpired and for the same customer id. */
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
        $admin = User::query()->find((int) ($data['u'] ?? 0));

        return $admin && $admin->isAdmin() && self::customerId($admin) === $customerId ? $admin : null;
    }

    /** A scheduled task or payment call signed by D-INDEX with our signing secret. */
    public static function adminFromSignedCall(array $meta, string $tool): ?User
    {
        $secret = (string) config('dindex.signing_secret');
        $t = (int) ($meta['dindex/timestamp'] ?? 0);
        if ($secret === '' || abs(time() - $t) > 300) {
            return null;
        }
        $customer = (string) ($meta['dindex/customer'] ?? '');
        $text = implode('.', [$t, $meta['dindex/initiator'] ?? '', $customer, $meta['dindex/idempotency-key'] ?? '', $tool]);
        if (! hash_equals('v1='.hash_hmac('sha256', $text, $secret), (string) ($meta['dindex/signature'] ?? ''))) {
            return null;
        }
        $publicId = str_starts_with($customer, 'rush-admin-') ? substr($customer, 11) : '';
        $admin = User::query()->where('public_id', $publicId)->first();

        return $admin && $admin->isAdmin() ? $admin : null;
    }

    private static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, 'dindex-agent|'.config('app.key'));
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
