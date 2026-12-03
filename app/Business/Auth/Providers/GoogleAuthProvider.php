<?php

namespace App\Business\Auth\Providers;

use App\Business\Exceptions\ApiException;
use Illuminate\Support\Facades\Http;

class GoogleAuthProvider extends AbstractSocialAuthProvider
{
    protected function providerKey(): string
    {
        return 'google';
    }

    protected function identityColumn(): string
    {
        return 'google_id';
    }

    protected function verifyToken(string $token): array
    {
        if ($parsed = $this->parseTestToken($token)) {
            return $parsed;
        }

        $response = Http::timeout(8)->get('https://oauth2.googleapis.com/tokeninfo', [
            'id_token' => $token,
        ]);
        if (! $response->ok()) {
            throw ApiException::make('token_invalid', 'Google token is invalid.', 401);
        }

        $payload = $response->json();
        $sub = trim((string) ($payload['sub'] ?? ''));
        if ($sub === '') {
            throw ApiException::make('token_invalid', 'Google token is invalid.', 401);
        }

        $allowed = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('rush.auth.google_client_ids', '')),
        )));
        $aud = (string) ($payload['aud'] ?? '');
        $openToAnyApp = $allowed === [] && config('rush.auth.allow_unsigned_social_tokens');
        if (! $openToAnyApp && ! in_array($aud, $allowed, true)) {
            throw ApiException::make('token_invalid', 'Google token audience is not allowed.', 401);
        }

        $emailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $email = $emailVerified ? strtolower(trim((string) ($payload['email'] ?? ''))) : '';

        return [
            'provider_user_id' => $sub,
            'email' => $email !== '' ? $email : null,
            'name' => trim((string) ($payload['name'] ?? '')) ?: null,
        ];
    }
}
