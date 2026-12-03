<?php

namespace App\Business\Auth\Providers;

use App\Business\Auth\Contracts\AuthProviderInterface;
use App\Business\Auth\DTO\AuthRequest;
use App\Business\Exceptions\ApiException;
use App\Business\Support\InviteCode;
use App\Data\Models\OsProvider;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Support\Str;

abstract class AbstractSocialAuthProvider implements AuthProviderInterface
{
    abstract protected function providerKey(): string;

    abstract protected function identityColumn(): string;

    /**
     * @return array{provider_user_id: string, email: ?string, name: ?string}
     */
    abstract protected function verifyToken(string $token): array;

    public function register(AuthRequest $request): User
    {
        if ($request->token === null || $request->token === '') {
            throw ApiException::make(
                'token_required',
                'A provider token is required for '.$this->providerKey().' registration.',
                422,
            );
        }

        $roleCode = $request->userType ?: 'personal';
        if (! in_array($roleCode, ['personal', 'store', 'driver'], true)) {
            throw ApiException::make('user_type_invalid', 'user_type must be personal, store, or driver.', 422);
        }

        $identity = $this->verifyToken($request->token);
        $column = $this->identityColumn();

        $existing = User::query()->where($column, $identity['provider_user_id'])->first();
        if ($existing) {
            return $this->assertSameApp($existing, $roleCode);
        }

        $linked = $this->linkExistingAccount($identity, $column, $roleCode, $request);
        if ($linked) {
            return $linked;
        }

        return $this->createUser($identity, $column, $roleCode, $request);
    }

    public function login(AuthRequest $request): User
    {
        if ($request->token === null || $request->token === '') {
            throw ApiException::make(
                'token_required',
                'A provider token is required for '.$this->providerKey().' login.',
                422,
            );
        }

        $identity = $this->verifyToken($request->token);
        $column = $this->identityColumn();
        $role = $this->requestedRole($request);

        $user = User::query()->where($column, $identity['provider_user_id'])->first();
        if ($user) {
            return $this->assertSameApp($user, $role);
        }

        $linked = $this->linkExistingAccount($identity, $column, $role, $request);
        if ($linked) {
            return $linked;
        }

        if ($this->normalizePhone($request->phone) === null) {
            throw ApiException::make(
                'phone_required',
                app()->getLocale() === 'ar'
                    ? 'اكتب رقم موبايلك ثم كمّل بجوجل.'
                    : 'Enter your mobile number, then continue with Google.',
                422,
            );
        }

        return $this->createUser($identity, $column, $role, $request);
    }

    /**
     * Reuse the account that owns the provider-verified email.
     *
     * @param  array{provider_user_id: string, email: ?string, name: ?string}  $identity
     */
    private function linkExistingAccount(array $identity, string $column, string $role, AuthRequest $request): ?User
    {
        $owner = null;
        if (! empty($identity['email'])) {
            $owner = User::query()->whereRaw('LOWER(email) = ?', [strtolower($identity['email'])])->first();
        }

        if (! $owner) {
            $this->assertPhoneIsFree($request->phone);

            return null;
        }

        $this->assertSameApp($owner, $role);
        if (filled($owner->{$column}) && $owner->{$column} !== $identity['provider_user_id']) {
            throw ApiException::make('email_taken', 'This account is already linked to another Google user.', 409);
        }

        $owner->forceFill([
            $column => $identity['provider_user_id'],
            'email' => $owner->email ?: ($identity['email'] ?? null),
            'name' => $owner->name ?: ($identity['name'] ?? $request->name),
        ])->save();

        return $owner->fresh();
    }

    /** A typed phone number proves nothing, so it must never open an existing account. */
    private function assertPhoneIsFree(?string $raw): void
    {
        $phone = $this->normalizePhone($raw);
        if ($phone !== null && User::query()->whereIn('phone', [$phone, '+'.$phone])->exists()) {
            throw ApiException::make(
                'phone_login_required',
                app()->getLocale() === 'ar'
                    ? 'يوجد حساب بهذا الرقم. سجّل الدخول برقم الموبايل.'
                    : 'An account already exists for this number. Sign in with your mobile number.',
                409,
            );
        }
    }

    private function requestedRole(AuthRequest $request): string
    {
        $role = $request->userType ?: 'personal';
        if (! in_array($role, ['personal', 'store', 'driver'], true)) {
            throw ApiException::make('user_type_invalid', 'user_type must be personal, store, or driver.', 422);
        }

        return $role;
    }

    private function assertSameApp(User $user, string $role): User
    {
        if ((int) $user->user_role_id === UserRole::ADMIN) {
            throw ApiException::make('forbidden', 'Admin accounts sign in from the dashboard only.', 403);
        }

        $isDriver = (int) $user->user_role_id === UserRole::DRIVER;
        if ($role === 'driver' && ! $isDriver) {
            throw ApiException::make('account_not_found', 'This Google account is not a driver account.', 404);
        }
        if ($role !== 'driver' && $isDriver) {
            throw ApiException::make('account_not_found', 'This Google account belongs to the driver app.', 404);
        }

        return $user;
    }

    private function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (strlen($digits) < 8) {
            return null;
        }

        return $digits;
    }

    /**
     * @param  array{provider_user_id: string, email: ?string, name: ?string}  $identity
     */
    private function createUser(array $identity, string $column, string $roleCode, AuthRequest $request): User
    {
        if (! empty($identity['email'])) {
            $emailOwner = User::query()->where('email', $identity['email'])->first();
            if ($emailOwner && blank($emailOwner->{$column})) {
                $emailOwner->forceFill([
                    $column => $identity['provider_user_id'],
                    'os_provider_id' => $emailOwner->os_provider_id ?: OsProvider::idFromCode($this->providerKey()),
                    'name' => $emailOwner->name ?: ($request->name ?: ($identity['name'] ?? null)),
                    'license_image_path' => $emailOwner->license_image_path ?: $request->licenseImagePath,
                ])->save();

                return $emailOwner->fresh();
            }

            if ($emailOwner && $emailOwner->{$column} !== $identity['provider_user_id']) {
                throw ApiException::make('email_taken', 'This email is already linked to another account.', 409);
            }
        }

        return User::query()->create([
            'public_id' => (string) Str::ulid(),
            'invite_code' => InviteCode::generate(),
            'name' => $request->name ?: ($identity['name'] ?? null),
            'email' => $identity['email'] ?: null,
            'phone' => $this->normalizePhone($request->phone) ?? $request->phone,
            $column => $identity['provider_user_id'],
            'user_role_id' => UserRole::idFromCode($roleCode),
            'preferred_language' => $request->preferredLanguage ?: 'en',
            'os_provider_id' => OsProvider::idFromCode($this->providerKey()),
            'license_image_path' => $request->licenseImagePath,
        ]);
    }

    /**
     * @return array{provider_user_id: string, email: ?string, name: ?string}|null
     */
    protected function parseTestToken(string $token): ?array
    {
        // Test tokens carry no proof of identity: local and automated tests only.
        if (! config('rush.auth.allow_unsigned_social_tokens') || ! str_starts_with($token, 'test:')) {
            return null;
        }

        $parts = explode(':', $token, 4);
        $id = $parts[1] ?? '';
        if ($id === '') {
            throw ApiException::make('token_invalid', 'Invalid test token.', 401);
        }

        return [
            'provider_user_id' => $id,
            'email' => ($parts[2] ?? '') !== '' ? $parts[2] : null,
            'name' => ($parts[3] ?? '') !== '' ? $parts[3] : null,
        ];
    }
}
