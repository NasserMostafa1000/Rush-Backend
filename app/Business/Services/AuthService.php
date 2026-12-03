<?php

namespace App\Business\Services;

use App\Business\Auth\DTO\AuthRequest;
use App\Business\Auth\Factories\AuthProviderFactory;
use App\Business\Exceptions\ApiException;
use App\Business\Presenters\UserApiPresenter;
use App\Business\Support\InviteCode;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;

class AuthService
{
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
    ): array {
        $licensePath = $licenseImage
            ? $this->r2->upload($licenseImage, 'licenses')
            : null;

        $request = new AuthRequest(
            loginProviderName: $loginProviderName,
            token: $token,
            phone: $phone,
            userType: $userType,
            preferredLanguage: $preferredLanguage,
            name: $name,
            inviteCode: $inviteCode,
            licenseImagePath: $licensePath,
        );

        $user = $this->factory->make($loginProviderName)->register($request);

        // New store/company accounts may be required to upload a license (config-gated).
        // Customer mobile currently registers stores via JSON without a file, so default is off.
        if (
            $user->wasRecentlyCreated
            && $userType === 'store'
            && blank($licensePath)
            && config('rush.auth.store_license_required')
        ) {
            $user->delete();
            throw ApiException::make('license_required', 'license_image is required for store/company registration.', 422);
        }

        // Persist R2 object key on the user row for store (and any upload).
        if ($licensePath) {
            $user->forceFill(['license_image_path' => $licensePath])->save();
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

        return ['exists' => $query->exists()];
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
    ): array {
        $request = new AuthRequest(
            loginProviderName: $loginProviderName,
            token: $token,
            phone: $phone,
            userType: $userType,
        );

        $user = $this->factory->make($loginProviderName)->login($request);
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

    public function updatePreferredLanguage(User $user, string $language): array
    {
        $language = strtolower(trim($language));
        if (! in_array($language, ['en', 'ar'], true)) {
            $language = 'en';
        }

        $user->forceFill(['preferred_language' => $language])->save();

        return ['user' => $this->present($user->fresh())];
    }

    /**
     * @return array{user: array}
     */
    public function acceptTerms(User $user): array
    {
        $user->forceFill(['terms_accepted_at' => now('UTC')])->save();

        return ['user' => $this->present($user->fresh())];
    }

    /**
     * Edit Profile (Figma: Change photo, Full name, Email address, Mobile number, language).
     *
     * @param  array{name?: ?string, email?: ?string, phone?: ?string, preferred_language?: ?string, push_notifications_enabled?: bool}  $data
     * @return array{user: array}
     */
    public function updateProfile(User $user, array $data, ?UploadedFile $profileImage = null): array
    {
        $updates = [];

        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $updates['name'] = trim((string) $data['name']);
        }

        if (array_key_exists('email', $data) && $data['email'] !== null && $data['email'] !== '') {
            $email = strtolower(trim((string) $data['email']));
            if (User::query()->where('email', $email)->where('id', '!=', $user->id)->exists()) {
                throw ApiException::make('email_taken', 'This email is already used by another account.', 409);
            }
            $updates['email'] = $email;
        }

        if (array_key_exists('phone', $data) && $data['phone'] !== null && $data['phone'] !== '') {
            $digits = preg_replace('/\D+/', '', (string) $data['phone']) ?? '';
            if (strlen($digits) < 8) {
                throw ApiException::make('phone_invalid', 'phone must contain at least 8 digits.', 422);
            }
            if (User::query()->where('phone', $digits)->where('id', '!=', $user->id)->exists()) {
                throw ApiException::make('phone_taken', 'This phone is already used by another account.', 409);
            }
            $updates['phone'] = $digits;
        }

        if (! empty($data['preferred_language'])) {
            $language = strtolower(trim((string) $data['preferred_language']));
            $updates['preferred_language'] = in_array($language, ['en', 'ar'], true) ? $language : 'en';
        }

        if (array_key_exists('push_notifications_enabled', $data) && $data['push_notifications_enabled'] !== null) {
            $updates['push_notifications_enabled'] = (bool) $data['push_notifications_enabled'];
        }

        if ($profileImage) {
            $updates['profile_image_path'] = $this->r2->upload($profileImage, 'profiles');
        }

        if ($updates !== []) {
            $user->forceFill($updates)->save();
        }

        return ['user' => $this->present($user->fresh())];
    }

    /**
     * Set password (first time) or change password (when one already exists).
     *
     * @param  array{password: string, password_confirmation: string, current_password?: ?string}  $data
     * @return array{user: array}
     */
    public function updatePassword(User $user, array $data): array
    {
        $password = (string) ($data['password'] ?? '');
        $confirmation = (string) ($data['password_confirmation'] ?? '');
        $hasPassword = filled($user->password);

        if (strlen($password) < 8) {
            throw ApiException::make('password_too_short', 'Password must be at least 8 characters.', 422);
        }

        if ($password !== $confirmation) {
            throw ApiException::make('password_mismatch', 'Password confirmation does not match.', 422);
        }

        if ($hasPassword) {
            $current = (string) ($data['current_password'] ?? '');
            if ($current === '') {
                throw ApiException::make('current_password_required', 'Current password is required.', 422);
            }
            if (! Hash::check($current, (string) $user->password)) {
                throw ApiException::make('current_password_invalid', 'Current password is incorrect.', 401);
            }
        }

        $user->forceFill(['password' => $password])->save();

        return ['user' => $this->present($user->fresh())];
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
