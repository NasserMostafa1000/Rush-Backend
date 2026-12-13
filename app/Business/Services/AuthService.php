<?php

namespace App\Business\Services;

use App\Business\Auth\DTO\AuthRequest;
use App\Business\Auth\Factories\AuthProviderFactory;
use App\Business\Exceptions\ApiException;
use App\Business\Presenters\UserApiPresenter;
use App\Business\Services\Concerns\UpdatesUserProfile;
use App\Business\Support\InviteCode;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Http\UploadedFile;

class AuthService
{
    use UpdatesUserProfile;

    public function __construct(
        private readonly AuthProviderFactory $factory,
        private readonly CloudflareR2Service $r2,
        private readonly DriverService $drivers,
        private readonly LocationService $locations,
        private readonly UserApiPresenter $userPresenter,
    ) {
    }

    /**
     * @return array{token: string, user: array}
     */
    public function register(
        string $loginProviderName,
        ?string $token,
        ?string $phone,
        string $userType,
        ?string $preferredLanguage = null,
        ?string $name = null,
        ?string $inviteCode = null,
        ?UploadedFile $licenseImage = null,
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $licenseNumber = null,
        ?string $otpToken = null,
    ): array {
        $request = new AuthRequest(
            loginProviderName: $loginProviderName,
            token: $token,
            phone: $phone,
            userType: $userType,
            preferredLanguage: $preferredLanguage,
            name: $name,
            inviteCode: $inviteCode,
            otpToken: $otpToken,
        );

        $user = $this->factory->make($loginProviderName)->register($request);

        // New store/company accounts may be required to upload a license (config-gated).
        // Customer mobile currently registers stores via JSON without a file, so default is off.
        if (
            $user->wasRecentlyCreated
            && $userType === 'store'
            && ! $licenseImage
            && config('rush.auth.store_license_required')
        ) {
            $user->delete();
            throw ApiException::make('license_required', 'license_image is required for store/company registration.', 422);
        }

        // Store the file only after the provider has verified the identity above.
        $licensePath = $licenseImage
            ? $this->r2->upload($licenseImage, 'licenses', $user->id)
            : null;
        if ($licensePath || filled($licenseNumber)) {
            $user->forceFill(array_filter([
                'license_image_path' => $licensePath,
                'license_number' => filled($licenseNumber) ? trim($licenseNumber) : null,
            ]))->save();
        }

        $this->finalizeNewUser($user, $inviteCode, $licensePath);

        if ($user->isDriver()) {
            $this->drivers->ensureProfile($user);
        }

        $this->maybeStoreLocation($user, $latitude, $longitude);

        return $this->issueToken($user->fresh());
    }

    /**
     * Public pre-OTP check: does this phone already have an account?
     *
     * @return array{exists: bool}
     */
    public function checkPhone(string $phone, ?string $userType = null): array
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) < 8) {
            throw ApiException::make('phone_invalid', 'phone must contain at least 8 digits.', 422);
        }

        $query = User::query()->where('phone', $digits);
        if ($userType !== null && $userType !== '') {
            if (! in_array($userType, ['personal', 'store', 'driver'], true)) {
                throw ApiException::make('user_type_invalid', 'user_type must be personal, store, or driver.', 422);
            }
            $query->where('user_role_id', UserRole::idFromCode($userType));
        }

        $user = $query->first();

        return [
            'exists' => $user !== null,
            'user_type' => $user ? UserRole::codeFromId((int) $user->user_role_id) : null,
        ];
    }

    /**
     * @return array{token: string, user: array}
     */
    public function login(
        string $loginProviderName,
        ?string $token,
        ?string $phone,
        ?float $latitude = null,
        ?float $longitude = null,
        ?string $userType = null,
        ?string $inviteCode = null,
        ?string $otpToken = null,
    ): array {
        $request = new AuthRequest(
            loginProviderName: $loginProviderName,
            token: $token,
            phone: $phone,
            userType: $userType,
            otpToken: $otpToken,
        );

        $startedAt = now()->subSecond();
        $user = $this->factory->make($loginProviderName)->login($request);
        // Social registration can still finish an invite link when login opens a just-created row.
        if ($inviteCode && $user->created_at?->gte($startedAt)) {
            $this->finalizeNewUser($user, $inviteCode, null);
        }
        $user->forceFill(['last_login_at' => now()])->save();
        if (! $user->invite_code) {
            $user->forceFill(['invite_code' => InviteCode::generate()])->save();
        }
        if ($user->isDriver()) {
            $this->drivers->ensureProfile($user);
        }

        $this->maybeStoreLocation($user, $latitude, $longitude);

        return $this->issueToken($user->fresh());
    }

    /**
     * Persist GPS + H3 for drivers (and any authenticated user that sends coords).
     *
     * @return array{location: array}
     */
    public function updateLocation(User $user, float $latitude, float $longitude): array
    {
        return ['location' => $this->locations->update($user, $latitude, $longitude)];
    }

    private function maybeStoreLocation(User $user, ?float $latitude, ?float $longitude): void
    {
        if ($latitude === null || $longitude === null) {
            return;
        }

        // Drivers always store location on login/open; others may send it optionally.
        $this->locations->update($user->fresh(), $latitude, $longitude);
    }

    public function me(User $user): array
    {
        return ['user' => $this->present($user)];
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    private function finalizeNewUser(User $user, ?string $inviteCode, ?string $licensePath): void
    {
        $updates = [];

        if (! $user->invite_code) {
            $updates['invite_code'] = InviteCode::generate();
        }

        if ($licensePath && ! $user->license_image_path) {
            $updates['license_image_path'] = $licensePath;
        }

        if ($inviteCode && ! $user->invited_by_user_id) {
            $inviter = User::query()
                ->where('invite_code', strtoupper(trim($inviteCode)))
                ->where('id', '!=', $user->id)
                ->first();
            if ($inviter) {
                $updates['invited_by_user_id'] = $inviter->id;
            }
        }

        if ($updates !== []) {
            $user->forceFill($updates)->save();
        }
    }

    /** @return array{token: string, user: array} */
    private function issueToken(User $user): array
    {
        $plain = $user->createToken('rush-api', ['*'])->plainTextToken;

        return [
            'token' => $plain,
            'user' => $this->present($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(User $user): array
    {
        return $this->userPresenter->present($user);
    }
}
