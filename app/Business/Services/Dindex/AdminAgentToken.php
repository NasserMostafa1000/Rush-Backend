<?php

namespace App\Business\Services\Dindex;

use App\Data\Models\User;
use Illuminate\Support\Facades\Log;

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

    /**
     * A scheduled task or payment call signed by D-INDEX with our signing secret.
     * HMAC-SHA256 of `{timestamp}.{initiator}.{customer}.{idempotency-key}.{tool}` → `v1=`+hex.
     */
    public static function adminFromSignedCall(array $meta, string $tool): ?User
    {
        $secret = (string) config('dindex.signing_secret');
        $customer = (string) ($meta['dindex/customer'] ?? '');
        $initiator = (string) ($meta['dindex/initiator'] ?? '');
        $idem = (string) ($meta['dindex/idempotency-key'] ?? '');
        $sent = self::normalizeSignature((string) ($meta['dindex/signature'] ?? ''));
        $t = self::unixSeconds($meta['dindex/timestamp'] ?? null);

        if ($secret === '') {
            self::reject('empty_secret', $tool, $meta);

            return null;
        }
        if ($t === null) {
            self::reject('bad_timestamp', $tool, $meta);

            return null;
        }
        if (abs(time() - $t) > 300) {
            self::reject('stale_timestamp', $tool, $meta, ['skew' => time() - $t, 't' => $t]);

            return null;
        }
        if ($sent === '' || $initiator === '' || $customer === '' || $idem === '') {
            self::reject('missing_fields', $tool, $meta, [
                'has_sig' => $sent !== '',
                'initiator' => $initiator,
                'has_customer' => $customer !== '',
                'has_idem' => $idem !== '',
            ]);

            return null;
        }

        $text = implode('.', [(string) $t, $initiator, $customer, $idem, $tool]);
        $expected = 'v1='.hash_hmac('sha256', $text, $secret);
        if (! self::sigEquals($expected, $sent)) {
            // Some stacks sign the timestamp exactly as JSON sent it (string).
            $rawT = $meta['dindex/timestamp'] ?? null;
            if (is_string($rawT) && $rawT !== (string) $t) {
                $alt = 'v1='.hash_hmac('sha256', implode('.', [$rawT, $initiator, $customer, $idem, $tool]), $secret);
                if (self::sigEquals($alt, $sent)) {
                    return self::adminFromCustomer($customer, $tool, $meta);
                }
            }
            self::reject('bad_signature', $tool, $meta, [
                'initiator' => $initiator,
                'customer' => $customer,
                'idem' => $idem,
            ]);

            return null;
        }

        return self::adminFromCustomer($customer, $tool, $meta);
    }

    private static function adminFromCustomer(string $customer, string $tool, array $meta): ?User
    {
        $publicId = str_starts_with($customer, 'rush-admin-') ? substr($customer, strlen('rush-admin-')) : '';
        $admin = $publicId !== '' ? User::query()->where('public_id', $publicId)->first() : null;
        if (! $admin || ! $admin->isAdmin()) {
            self::reject('admin_not_found', $tool, $meta, ['customer' => $customer]);

            return null;
        }

        return $admin;
    }

    /** @param mixed $value */
    private static function unixSeconds(mixed $value): ?int
    {
        if (is_int($value)) {
            $t = $value;
        } elseif (is_float($value)) {
            $t = (int) $value;
        } elseif (is_string($value) && is_numeric($value)) {
            $t = (int) $value;
        } else {
            return null;
        }
        // Tolerate millisecond clocks.
        if ($t > 1_000_000_000_000) {
            $t = (int) floor($t / 1000);
        }

        return $t > 0 ? $t : null;
    }

    private static function normalizeSignature(string $signature): string
    {
        $signature = trim($signature);
        if ($signature === '') {
            return '';
        }

        return str_starts_with($signature, 'v1=') ? $signature : 'v1='.$signature;
    }

    private static function sigEquals(string $expected, string $sent): bool
    {
        if (strlen($expected) !== strlen($sent)) {
            return false;
        }

        return hash_equals($expected, $sent);
    }

    /** @param array<string, mixed> $extra */
    private static function reject(string $reason, string $tool, array $meta, array $extra = []): void
    {
        Log::warning('dindex.signed_call.rejected', array_merge([
            'reason' => $reason,
            'tool' => $tool,
            'meta_keys' => array_keys($meta),
        ], $extra));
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
