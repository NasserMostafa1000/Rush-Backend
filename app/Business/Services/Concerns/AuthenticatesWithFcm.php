<?php

namespace App\Business\Services\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Service-account credentials and OAuth tokens for FCM.
 */
trait AuthenticatesWithFcm
{
    private function projectId(): string
    {
        $configured = trim((string) config('services.fcm.project_id', ''));
        if ($configured !== '') {
            return $configured;
        }

        $credentials = $this->credentials();
        $projectId = trim((string) ($credentials['project_id'] ?? ''));
        if ($projectId === '') {
            throw new RuntimeException('Firebase project_id missing.');
        }

        return $projectId;
    }

    /**
     * @return array<string, mixed>
     */
    private function credentials(): array
    {
        $path = (string) config('services.fcm.credentials');
        if ($path === '') {
            throw new RuntimeException('FIREBASE_CREDENTIALS is not configured.');
        }

        $absolute = str_starts_with($path, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1
            ? $path
            : base_path($path);

        if (! is_file($absolute)) {
            throw new RuntimeException("Firebase credentials file not found: {$absolute}");
        }

        $json = json_decode((string) file_get_contents($absolute), true);
        if (! is_array($json)) {
            throw new RuntimeException('Firebase credentials JSON is invalid.');
        }

        return $json;
    }

    private function accessToken(): string
    {
        return Cache::remember('rush:fcm:access_token', now()->addMinutes(50), function (): string {
            $credentials = $this->credentials();
            $clientEmail = (string) ($credentials['client_email'] ?? '');
            $privateKey = (string) ($credentials['private_key'] ?? '');
            $tokenUri = (string) ($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token');

            if ($clientEmail === '' || $privateKey === '') {
                throw new RuntimeException('Firebase service account is incomplete.');
            }

            $now = time();
            $jwtHeader = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $jwtClaim = $this->base64UrlEncode(json_encode([
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));
            $unsigned = $jwtHeader.'.'.$jwtClaim;

            $signature = '';
            $ok = openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256);
            if (! $ok) {
                throw new RuntimeException('Unable to sign Firebase JWT.');
            }

            $assertion = $unsigned.'.'.$this->base64UrlEncode($signature);
            $response = Http::asForm()->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);

            if (! $response->successful()) {
                throw new RuntimeException('Firebase OAuth token request failed: '.$response->body());
            }

            $accessToken = (string) $response->json('access_token');
            if ($accessToken === '') {
                throw new RuntimeException('Firebase OAuth response missing access_token.');
            }

            return $accessToken;
        });
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
