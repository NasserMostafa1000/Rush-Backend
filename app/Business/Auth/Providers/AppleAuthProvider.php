<?php

namespace App\Business\Auth\Providers;

use App\Business\Exceptions\ApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class AppleAuthProvider extends AbstractSocialAuthProvider
{
    private const KEYS_URL = 'https://appleid.apple.com/auth/keys';

    private const ISSUER = 'https://appleid.apple.com';

    protected function providerKey(): string
    {
        return 'apple';
    }

    protected function identityColumn(): string
    {
        return 'apple_id';
    }

    /**
     * Verifies the identity token from "Sign in with Apple" (RS256, Apple JWKS).
     */
    protected function verifyToken(string $token): array
    {
        if ($parsed = $this->parseTestToken($token)) {
            return $parsed;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw $this->invalid();
        }

        $header = json_decode($this->decode($parts[0]), true);
        $claims = json_decode($this->decode($parts[1]), true);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? '') !== 'RS256') {
            throw $this->invalid();
        }

        $pem = $this->publicKey((string) ($header['kid'] ?? ''));
        $signature = $this->decode($parts[2]);
        if (! $pem || openssl_verify($parts[0].'.'.$parts[1], $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            throw $this->invalid();
        }

        $allowed = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('rush.auth.apple_client_ids', 'ae.rush.rush-customer,ae.rush.rush-driver')),
        )));
        if (($claims['iss'] ?? '') !== self::ISSUER
            || ! in_array((string) ($claims['aud'] ?? ''), $allowed, true)
            || (int) ($claims['exp'] ?? 0) < time()) {
            throw $this->invalid();
        }

        $sub = trim((string) ($claims['sub'] ?? ''));
        if ($sub === '') {
            throw $this->invalid();
        }

        $verified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $email = $verified ? strtolower(trim((string) ($claims['email'] ?? ''))) : '';

        return [
            'provider_user_id' => $sub,
            'email' => $email !== '' ? $email : null,
            // Apple sends the name to the app only; it arrives as the request name.
            'name' => null,
        ];
    }

    private function publicKey(string $kid): ?string
    {
        $keys = Cache::remember('apple_auth_keys', 3600, function () {
            $res = Http::timeout(8)->get(self::KEYS_URL);

            return $res->ok() ? (array) ($res->json('keys') ?? []) : [];
        });

        foreach ($keys as $key) {
            if (($key['kid'] ?? null) === $kid && isset($key['n'], $key['e'])) {
                return $this->rsaPem($this->decode($key['n']), $this->decode($key['e']));
            }
        }

        // Apple rotates keys: refresh once when the kid is unknown.
        Cache::forget('apple_auth_keys');

        return null;
    }

    /** DER-encodes an RSA public key (modulus + exponent) as a PEM. */
    private function rsaPem(string $n, string $e): string
    {
        $int = fn (string $v) => "\x02".$this->len(ltrim($v, "\x00") === '' ? "\x00" : (ord($v[0]) > 0x7F ? "\x00".$v : $v));
        $rsa = $this->seq($int($n).$int($e));
        $algo = $this->seq("\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01\x05\x00");
        $spki = $this->seq($algo."\x03".$this->len("\x00".$rsa));

        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($spki), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    private function seq(string $body): string
    {
        return "\x30".$this->len($body);
    }

    /** Length-prefixes [$body] (DER definite length). */
    private function len(string $body): string
    {
        $l = strlen($body);
        if ($l < 0x80) {
            return chr($l).$body;
        }
        $bytes = ltrim(pack('N', $l), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes.$body;
    }

    private function decode(string $part): string
    {
        return (string) base64_decode(strtr($part, '-_', '+/').str_repeat('=', (4 - strlen($part) % 4) % 4), true);
    }

    private function invalid(): ApiException
    {
        return ApiException::make('token_invalid', 'Apple sign-in could not be verified.', 401);
    }
}
