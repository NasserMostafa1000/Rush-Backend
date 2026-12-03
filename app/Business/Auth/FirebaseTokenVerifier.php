<?php

namespace App\Business\Auth;

use App\Business\Exceptions\ApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Verifies Firebase Auth ID tokens (signature, project, expiry) without the Admin SDK.
 *
 * @see https://firebase.google.com/docs/auth/admin/verify-id-tokens#verify_id_tokens_using_a_third-party_jwt_library
 */
class FirebaseTokenVerifier
{
    private const CERTS_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    private const LEEWAY_SECONDS = 60;

    /** Returns the SMS-verified phone number in the token, digits only. */
    public function verifiedPhone(string $token): string
    {
        $phone = preg_replace('/\D+/', '', (string) ($this->claims($token)['phone_number'] ?? '')) ?? '';
        if ($phone === '') {
            throw $this->invalid();
        }

        return $phone;
    }

    /** @return array<string, mixed> */
    private function claims(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw $this->invalid();
        }

        $header = json_decode($this->decode($parts[0]), true);
        $claims = json_decode($this->decode($parts[1]), true);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? null) !== 'RS256') {
            throw $this->invalid();
        }

        $kid = $header['kid'] ?? null;
        $certificate = is_string($kid) ? ($this->certificates()[$kid] ?? null) : null;
        $signature = $this->decode($parts[2]);
        if (! $certificate || openssl_verify($parts[0].'.'.$parts[1], $signature, $certificate, OPENSSL_ALGO_SHA256) !== 1) {
            throw $this->invalid();
        }

        $project = (string) config('rush.auth.firebase_project_id');
        $now = time();
        $valid = $project !== ''
            && ($claims['aud'] ?? null) === $project
            && ($claims['iss'] ?? null) === 'https://securetoken.google.com/'.$project
            && is_string($claims['sub'] ?? null) && $claims['sub'] !== ''
            && (int) ($claims['exp'] ?? 0) > $now - self::LEEWAY_SECONDS
            && (int) ($claims['iat'] ?? PHP_INT_MAX) <= $now + self::LEEWAY_SECONDS
            && (int) ($claims['auth_time'] ?? PHP_INT_MAX) <= $now + self::LEEWAY_SECONDS;
        if (! $valid) {
            throw $this->invalid();
        }

        return $claims;
    }

    /** @return array<string, string> */
    private function certificates(): array
    {
        return Cache::remember('firebase_auth_certs', 3600, function () {
            $response = Http::timeout(8)->get(self::CERTS_URL);
            if (! $response->ok() || ! is_array($response->json())) {
                throw ApiException::make('otp_unavailable', 'Phone verification is temporarily unavailable.', 503);
            }

            return $response->json();
        });
    }

    private function decode(string $part): string
    {
        return (string) base64_decode(strtr($part, '-_', '+/'), true);
    }

    private function invalid(): ApiException
    {
        return ApiException::make('otp_invalid', 'Phone verification failed. Request a new code.', 401);
    }
}
