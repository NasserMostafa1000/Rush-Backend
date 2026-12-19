<?php

namespace App\Business\Auth\Providers;

use App\Business\Auth\Contracts\AuthProviderInterface;
use App\Business\Auth\DTO\AuthRequest;
use App\Business\Auth\FirebaseTokenVerifier;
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

        $roleCode = $this->requestedRole($request);
        $identity = $this->verifyToken($request->token);
        $phone = $this->requireVerifiedPhone($request);
        $column = $this->identityColumn();

        $existing = User::query()->where($column, $identity['provider_user_id'])->first();
        if ($existing) {
            return $this->openVerifiedAccount($existing, $roleCode, $phone);
        }

        $byPhone = $this->findByPhone($phone);
        if ($byPhone) {
            return $this->linkProvider($byPhone, $identity, $column, $roleCode, $request, $phone);
        }

        $linked = $this->linkExistingAccount($identity, $column, $roleCode, $request, $phone);
        if ($linked) {
            return $linked;
        }

        return $this->createUser($identity, $column, $roleCode, $request, $phone);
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
            $this->assertNotAdmin($user);
        } elseif (! empty($identity['email'])) {
            $owner = User::query()->whereRaw('LOWER(email) = ?', [strtolower($identity['email'])])->first();
            if ($owner) {
                $this->assertNotAdmin($owner);
            }
        }

        $phone = $this->requireVerifiedPhone($request);

        if ($user) {
            return $this->openVerifiedAccount($user, $role, $phone);
        }

        $byPhone = $this->findByPhone($phone);
        if ($byPhone) {
            return $this->linkProvider($byPhone, $identity, $column, $role, $request, $phone);
        }

        $linked = $this->linkExistingAccount($identity, $column, $role, $request, $phone);
        if ($linked) {
            return $linked;
        }

        throw ApiException::make(
            'account_not_found',
            app()->getLocale() === 'ar'
                ? 'لا يوجد حساب بهذا الرقم. أنشئ حساباً أولاً.'
                : 'No account found for this phone. Register first.',
            404,
        );
    }

    /**
     * Every social login and registration proves the phone with the SMS code.
     */
    private function requireVerifiedPhone(AuthRequest $request): string
    {
        $phone = $this->normalizePhone($request->phone);
        if ($phone === null) {
            throw ApiException::make(
                'phone_required',
                app()->getLocale() === 'ar'
                    ? 'أدخل رقم هاتفك ثم تابع باستخدام جوجل.'
                    : 'Enter your mobile number, then continue with Google.',
                422,
            );
        }

        if (! config('rush.auth.phone_otp_required')) {
            return $phone;
        }

        $otp = trim((string) $request->otpToken);
        if ($otp === '') {
            throw ApiException::make('otp_required', 'OTP is required.', 422);
        }

        $demo = config('rush.auth.phone_otp_demo');
        if ($demo && hash_equals((string) $demo, $otp)) {
            return $phone;
        }

        if (! hash_equals($phone, app(FirebaseTokenVerifier::class)->verifiedPhone($otp))) {
            throw ApiException::make('otp_invalid', 'Phone verification failed. Request a new code.', 401);
        }

        return $phone;
    }

    private function openVerifiedAccount(User $user, string $role, string $phone): User
    {
        $this->assertSameApp($user, $role);
        $this->assertPhoneMatches($user, $phone);
        $this->rememberVerifiedPhone($user, $phone);

        return $user->fresh();
    }

    /**
     * @param  array{provider_user_id: string, email: ?string, name: ?string}  $identity
     */
    private function linkProvider(
        User $user,
        array $identity,
        string $column,
        string $role,
        AuthRequest $request,
        string $phone,
    ): User {
        $this->assertSameApp($user, $role);
        $this->assertPhoneMatches($user, $phone);
        if (filled($user->{$column}) && $user->{$column} !== $identity['provider_user_id']) {
            throw ApiException::make('email_taken', 'This account is already linked to another Google user.', 409);
        }

        $user->forceFill([
            $column => $identity['provider_user_id'],
            'email' => $user->email ?: ($identity['email'] ?? null),
            'name' => $user->name ?: ($identity['name'] ?? $request->name),
            'os_provider_id' => $user->os_provider_id ?: OsProvider::idFromCode($this->providerKey()),
        ])->save();
        $this->rememberVerifiedPhone($user, $phone);

        return $user->fresh();
    }

    /**
     * Reuse the account that owns the provider-verified email.
     *
     * @param  array{provider_user_id: string, email: ?string, name: ?string}  $identity
     */
    private function linkExistingAccount(
        array $identity,
        string $column,
        string $role,
        AuthRequest $request,
        string $phone,
    ): ?User {
        if (empty($identity['email'])) {
            return null;
        }

        $owner = User::query()->whereRaw('LOWER(email) = ?', [strtolower($identity['email'])])->first();
        if (! $owner) {
            return null;
        }

        return $this->linkProvider($owner, $identity, $column, $role, $request, $phone);
    }

    private function findByPhone(string $phone): ?User
    {
        return User::query()->whereIn('phone', [$phone, '+'.$phone])->first();
    }

    private function assertPhoneMatches(User $user, string $phone): void
    {
        $stored = preg_replace('/\D+/', '', (string) $user->phone) ?? '';
        if ($stored !== '' && $stored !== $phone) {
            throw ApiException::make(
                'phone_mismatch',
                app()->getLocale() === 'ar'
                    ? 'رقم الهاتف لا يطابق الحساب.'
                    : 'This mobile number does not match the account.',
                409,
            );
        }
    }

    private function rememberVerifiedPhone(User $user, string $phone): void
    {
        $updates = [];
        if ($this->normalizePhone($user->phone) === null) {
            $updates['phone'] = $phone;
        }
        if (config('rush.auth.phone_otp_required') && ! $user->phone_verified_at) {
            $updates['phone_verified_at'] = now();
        }
        if ($updates !== []) {
            $user->forceFill($updates)->save();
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

    private function assertNotAdmin(User $user): void
    {
        if ((int) $user->user_role_id === UserRole::ADMIN) {
            throw ApiException::make('forbidden', 'Admin accounts sign in from the dashboard only.', 403);
        }
    }

    private function assertSameApp(User $user, string $role): User
    {
        $this->assertNotAdmin($user);

        $isDriver = (int) $user->user_role_id === UserRole::DRIVER;
        if ($role === 'driver' && ! $isDriver) {
            throw ApiException::make('account_not_found', 'This Google account is not a driver account.', 404);
        }
        if ($role !== 'driver' && $isDriver) {
            throw ApiException::make('account_not_found', 'This Google account belongs to the driver app.', 404);
        }
        if ($role !== 'driver' && (int) $user->user_role_id !== UserRole::idFromCode($role)) {
            throw ApiException::make('account_type_mismatch', app()->getLocale() === 'ar' ? 'هذا الرقم مسجّل بنوع حساب مختلف. اختر نوع الحساب الصحيح.' : 'This number is registered as a different account type. Choose the correct account type.', 409);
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
    private function createUser(array $identity, string $column, string $roleCode, AuthRequest $request, string $phone): User
    {
        if (! empty($identity['email'])) {
            $emailOwner = User::query()->whereRaw('LOWER(email) = ?', [strtolower($identity['email'])])->first();
            if ($emailOwner) {
                return $this->linkProvider($emailOwner, $identity, $column, $roleCode, $request, $phone);
            }
        }

        User::releaseDeletedIdentity($phone, $identity['email'] ?: null, $column, $identity['provider_user_id']);

        return User::query()->create([
            'public_id' => (string) Str::ulid(),
            'invite_code' => InviteCode::generate(),
            'name' => $request->name ?: ($identity['name'] ?? null),
            'email' => $identity['email'] ?: null,
            'phone' => $phone,
            'phone_verified_at' => config('rush.auth.phone_otp_required') ? now() : null,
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
