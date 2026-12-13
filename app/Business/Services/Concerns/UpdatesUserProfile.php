<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Data\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;

/**
 * Profile, language, terms and password updates.
 */
trait UpdatesUserProfile
{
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

        // A driver's new photo replaces the sign-up photo everywhere (app + dashboard).
        if (isset($updates['profile_image_path']) && $user->driverProfile) {
            $user->driverProfile->forceFill(['personal_photo_path' => $updates['profile_image_path']])->save();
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
}
