<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use App\Business\Services\Concerns\BuildsDriverProfile;
use App\Business\Services\Concerns\ManagesDriverChangeRequests;
use App\Business\Services\Concerns\ManagesDriverVehicle;
use App\Business\Services\Concerns\ManagesDriverVerification;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Http\UploadedFile;

class DriverService
{
    use BuildsDriverProfile;
    use ManagesDriverChangeRequests;
    use ManagesDriverVehicle;
    use ManagesDriverVerification;

    public function __construct(
        private readonly CloudflareR2Service $r2,
        private readonly CatalogService $catalog,
        private readonly SmartCache $cache,
        private readonly NotificationService $notifications,
    ) {
    }

    public function ensureProfile(User $user): DriverProfile
    {
        $this->assertDriver($user);

        return DriverProfile::query()->firstOrCreate(
            ['user_id' => $user->id],
            ['verification_status' => DriverProfile::STATUS_INCOMPLETE],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{driver: array}
     */
    public function updateIdentity(User $user, array $data): array
    {
        $profile = $this->ensureProfile($user);
        $updates = [];

        if (array_key_exists('national_id_number', $data) && $data['national_id_number'] !== null) {
            $updates['national_id_number'] = trim((string) $data['national_id_number']);
        }

        if (array_key_exists('service_area', $data) && $data['service_area'] !== null) {
            $updates['service_area'] = trim((string) $data['service_area']) ?: null;
        }

        if (array_key_exists('emergency_contact_name', $data) && $data['emergency_contact_name'] !== null) {
            $updates['emergency_contact_name'] = trim((string) $data['emergency_contact_name']) ?: null;
        }

        if (array_key_exists('emergency_contact_phone', $data) && $data['emergency_contact_phone'] !== null) {
            $phone = $this->normalizePhone((string) $data['emergency_contact_phone'], allowEmpty: true);
            $updates['emergency_contact_phone'] = $phone;
        }

        if (array_key_exists('bank_name', $data) && $data['bank_name'] !== null) {
            $updates['bank_name'] = trim((string) $data['bank_name']) ?: null;
        }

        if (array_key_exists('iban', $data) && $data['iban'] !== null) {
            $updates['iban'] = strtoupper(preg_replace('/\s+/', '', (string) $data['iban']) ?? '') ?: null;
        }

        if (array_key_exists('ziina_payment_link', $data) && $data['ziina_payment_link'] !== null) {
            $updates['ziina_payment_link'] = trim((string) $data['ziina_payment_link']) ?: null;
        }

        $name = array_key_exists('name', $data) && $data['name'] !== null ? trim((string) $data['name']) : '';

        if ($this->stagesChanges($profile)) {
            // Approved driver: wait for the admin, keep the live data.
            $changes = array_filter($updates, fn ($v, $k) => $profile->{$k} !== $v, ARRAY_FILTER_USE_BOTH);
            if ($name !== '' && $name !== $user->name) {
                $changes['name'] = $name;
            }
            if ($changes !== []) {
                $this->stageChanges($user, $profile, $changes);
            }

            return ['driver' => $this->present($user->fresh())];
        }

        if ($updates !== []) {
            $this->applySensitiveChange($profile, $updates);
        }

        if ($name !== '') {
            $user->forceFill(['name' => $name])->save();
        }

        $this->cache->invalidateDriverProfile((int) $user->id);

        return ['driver' => $this->present($user->fresh())];
    }

    /**
     * @return array{driver: array}
     */
    public function updateDocuments(
        User $user,
        ?UploadedFile $nationalIdFront = null,
        ?UploadedFile $nationalIdBack = null,
        ?UploadedFile $personalPhoto = null,
        ?UploadedFile $drivingLicenseFront = null,
    ): array {
        $profile = $this->ensureProfile($user);
        $updates = [];
        $idDocTouched = false;

        if ($this->stagesChanges($profile)) {
            $staged = array_filter([
                'national_id_front_path' => $nationalIdFront ? $this->r2->upload($nationalIdFront, 'drivers/id') : null,
                'national_id_back_path' => $nationalIdBack ? $this->r2->upload($nationalIdBack, 'drivers/id') : null,
                'personal_photo_path' => $personalPhoto ? $this->r2->upload($personalPhoto, 'drivers/photos') : null,
                'driving_license_front_path' => $drivingLicenseFront ? $this->r2->upload($drivingLicenseFront, 'drivers/licenses') : null,
            ]);
            if ($staged === []) {
                throw ApiException::make('documents_required', 'At least one document file is required.', 422);
            }
            $this->stageChanges($user, $profile, $staged);

            return ['driver' => $this->present($user->fresh())];
        }

        if ($nationalIdFront) {
            $this->r2->delete($profile->national_id_front_path);
            $updates['national_id_front_path'] = $this->r2->upload($nationalIdFront, 'drivers/id');
            $idDocTouched = true;
        }
        if ($nationalIdBack) {
            $this->r2->delete($profile->national_id_back_path);
            $updates['national_id_back_path'] = $this->r2->upload($nationalIdBack, 'drivers/id');
            $idDocTouched = true;
        }
        if ($personalPhoto) {
            $path = $this->r2->upload($personalPhoto, 'drivers/photos');
            $updates['personal_photo_path'] = $path;
            $user->forceFill(['profile_image_path' => $path])->save();
        }
        if ($drivingLicenseFront) {
            $path = $this->r2->upload($drivingLicenseFront, 'drivers/licenses');
            $updates['driving_license_front_path'] = $path;
            $user->forceFill(['license_image_path' => $path])->save();
        }

        if ($updates === []) {
            throw ApiException::make('documents_required', 'At least one document file is required.', 422);
        }

        // Mark ID images as draft until the driver finishes registration/submit.
        if ($idDocTouched && $profile->verification_status === DriverProfile::STATUS_INCOMPLETE) {
            $updates['id_docs_draft_at'] = now();
        }

        $this->applySensitiveChange($profile, $updates);
        $this->cache->invalidateDriverProfile((int) $user->id);

        return ['driver' => $this->present($user->fresh())];
    }

    private function applySensitiveChange(DriverProfile $profile, array $updates): void
    {
        if ($profile->verification_status === DriverProfile::STATUS_APPROVED) {
            $updates['verification_status'] = DriverProfile::STATUS_UNDER_REVIEW;
            $updates['verified_at'] = null;
            $updates['submitted_at'] = now();
        } elseif ($profile->verification_status === DriverProfile::STATUS_REJECTED && $updates !== []) {
            $updates['verification_status'] = DriverProfile::STATUS_INCOMPLETE;
            $updates['verified_at'] = null;
        }

        if ($updates !== []) {
            $profile->forceFill($updates)->save();
        } elseif ($profile->verification_status === DriverProfile::STATUS_APPROVED) {
            $profile->forceFill([
                'verification_status' => DriverProfile::STATUS_UNDER_REVIEW,
                'verified_at' => null,
                'submitted_at' => now(),
            ])->save();
        }
    }

    private function normalizePhone(string $phone, bool $allowEmpty = false): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return $allowEmpty ? null : throw ApiException::make('phone_invalid', 'phone is invalid.', 422);
        }
        if (strlen($digits) < 8) {
            throw ApiException::make('phone_invalid', 'phone must contain at least 8 digits.', 422);
        }

        return $digits;
    }

    private function assertDriver(User $user): void
    {
        if ((int) $user->user_role_id !== UserRole::DRIVER) {
            throw ApiException::make('driver_only', 'This action is only available for drivers.', 403);
        }
    }
}
