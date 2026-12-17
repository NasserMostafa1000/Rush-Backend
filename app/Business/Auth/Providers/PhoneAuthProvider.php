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

class PhoneAuthProvider implements AuthProviderInterface
{
    public function __construct(private readonly FirebaseTokenVerifier $firebase)
    {
    }

    public function register(AuthRequest $request): User
    {
        $phone = $this->normalizePhone($request->phone);
        if ($phone === null) {
            throw ApiException::make('phone_required', 'phone is required for phone registration.', 422);
        }

        $roleCode = $request->userType ?: 'personal';
        if (! in_array($roleCode, ['personal', 'store', 'driver'], true)) {
            throw ApiException::make('user_type_invalid', 'user_type must be personal, store, or driver.', 422);
        }

        User::assertIdentityNotDeleted($phone);
        $this->assertOtpIfRequired($phone, $request->token);

        if (User::query()->where('phone', $phone)->exists()) {
            throw ApiException::make('account_exists', 'An account already exists for this phone. Use login instead.', 409);
        }

        return User::query()->create([
            'public_id' => (string) Str::ulid(),
            'invite_code' => InviteCode::generate(),
            'name' => $request->name,
            'phone' => $phone,
            'user_role_id' => UserRole::idFromCode($roleCode),
            'preferred_language' => $request->preferredLanguage ?: 'en',
            'os_provider_id' => OsProvider::PHONE,
            'phone_verified_at' => now(),
            'license_image_path' => $request->licenseImagePath,
        ]);
    }

    public function login(AuthRequest $request): User
    {
        $phone = $this->normalizePhone($request->phone);
        if ($phone === null) {
            throw ApiException::make('phone_required', 'phone is required for phone login.', 422);
        }

        // Existence before OTP so clients can detect missing accounts without a code.
        $user = User::query()->where('phone', $phone)->first();
        if (! $user) {
            User::assertIdentityNotDeleted($phone);
            throw ApiException::make('account_not_found', 'No account found for this phone. Register first.', 404);
        }
        if (in_array($request->userType, ['personal', 'store', 'driver'], true)
            && (int) $user->user_role_id !== UserRole::idFromCode($request->userType)) {
            throw ApiException::make('account_type_mismatch', app()->getLocale() === 'ar' ? 'هذا الرقم مسجّل بنوع حساب مختلف. اختر نوع الحساب الصحيح.' : 'This number is registered as a different account type. Choose the correct account type.', 409);
        }

        $this->assertOtpIfRequired($phone, $request->token);

        return $user;
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 8) {
            throw ApiException::make('phone_invalid', 'phone must contain at least 8 digits.', 422);
        }

        return $digits;
    }

    private function assertOtpIfRequired(string $phone, ?string $otp): void
    {
        if (! config('rush.auth.phone_otp_required')) {
            return;
        }

        if ($otp === null || $otp === '') {
            throw ApiException::make('otp_required', 'OTP (token) is required for phone auth.', 422);
        }

        // Fixed demo code for local work only; config disables it in production.
        $demo = config('rush.auth.phone_otp_demo');
        if ($demo && hash_equals((string) $demo, $otp)) {
            return;
        }

        if (! hash_equals($phone, $this->firebase->verifiedPhone($otp))) {
            throw ApiException::make('otp_invalid', 'Phone verification failed. Request a new code.', 401);
        }
    }
}
