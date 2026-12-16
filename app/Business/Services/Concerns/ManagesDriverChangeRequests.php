<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An approved driver's edits do not go live at once: they wait in
 * `pending_changes` (old data and documents stay in use) until the admin
 * approves them. The admin may also ask a driver to fix specific fields.
 */
trait ManagesDriverChangeRequests
{
    /** Profile columns that hold an uploaded file. */
    private const FILE_KEYS = [
        'national_id_front_path',
        'national_id_back_path',
        'personal_photo_path',
        'driving_license_front_path',
    ];

    /** Fields the admin can ask a driver to fix. */
    public const REQUESTABLE_FIELDS = [
        'name',
        'national_id_number',
        'national_id_front',
        'national_id_back',
        'personal_photo',
        'driving_license',
        'vehicle',
        'vehicle_image',
        'vehicle_document',
        'emergency_contact',
        'bank',
    ];

    private function stagesChanges(DriverProfile $profile): bool
    {
        return $profile->verification_status === DriverProfile::STATUS_APPROVED;
    }

    /**
     * Merge edits into the pending request. A file staged earlier for the
     * same slot is deleted (it was never live).
     *
     * @param  array<string, mixed>  $changes
     */
    private function stageChanges(User $user, DriverProfile $profile, array $changes): void
    {
        $pending = $profile->pending_changes ?? [];
        foreach ($changes as $key => $value) {
            if (in_array($key, self::FILE_KEYS, true) && isset($pending[$key]) && $pending[$key] !== $value) {
                $this->r2->delete($pending[$key]);
            }
            if ($key === 'vehicle' && isset($pending['vehicle']) && is_array($value)) {
                foreach (['vehicle_image_path', 'document_path'] as $f) {
                    if (isset($pending['vehicle'][$f], $value[$f]) && $pending['vehicle'][$f] !== $value[$f]) {
                        $this->r2->delete($pending['vehicle'][$f]);
                    }
                }
                $value = array_merge($pending['vehicle'], array_filter($value, fn ($v) => $v !== null));
            }
            $pending[$key] = $value;
        }

        $first = empty($profile->pending_changes);
        $profile->forceFill([
            'pending_changes' => $pending,
            'pending_submitted_at' => now(),
        ])->save();
        $this->cache->invalidateDriverProfile((int) $user->id);

        if ($first) {
            $this->safePush($user, [
                'title_en' => 'Changes sent for review',
                'title_ar' => 'تم إرسال التعديلات للمراجعة',
                'body_en' => 'Your current details stay active until the admin approves the changes.',
                'body_ar' => 'بياناتك الحالية تظل فعّالة حتى يوافق المسؤول على التعديلات.',
                'route' => '/home',
                'data' => ['type' => 'driver_changes_pending', 'category' => 'Documents'],
            ]);
        }
    }

    /** Admin approves: pending data goes live, replaced files are deleted. */
    public function approvePendingChanges(User $driver): void
    {
        $profile = $this->ensureProfile($driver);
        $pending = $profile->pending_changes ?? [];
        if ($pending === []) {
            throw ApiException::make('no_pending_changes', 'There are no pending changes.', 422);
        }

        DB::transaction(function () use ($driver, $profile, $pending) {
            $updates = [];
            foreach ($pending as $key => $value) {
                if ($key === 'name') {
                    $driver->forceFill(['name' => $value])->save();
                } elseif ($key === 'vehicle') {
                    $this->applyVehicleChange($driver, (array) $value);
                } elseif (in_array($key, self::FILE_KEYS, true)) {
                    if ($profile->{$key} && $profile->{$key} !== $value) {
                        $this->r2->delete($profile->{$key});
                    }
                    $updates[$key] = $value;
                    if ($key === 'personal_photo_path') {
                        $driver->forceFill(['profile_image_path' => $value])->save();
                    } elseif ($key === 'driving_license_front_path') {
                        $driver->forceFill(['license_image_path' => $value])->save();
                    }
                } else {
                    $updates[$key] = $value;
                }
            }
            $updates['pending_changes'] = null;
            $updates['pending_submitted_at'] = null;
            $profile->forceFill($updates)->save();
        });

        $this->cache->invalidateDriverProfile((int) $driver->id);
        $this->safePush($driver, [
            'title_en' => 'Changes approved',
            'title_ar' => 'تمت الموافقة على التعديلات',
            'body_en' => 'Your updated details are now active.',
            'body_ar' => 'بياناتك المحدّثة أصبحت فعّالة الآن.',
            'route' => '/home',
            'data' => ['type' => 'driver_changes_approved', 'category' => 'Documents'],
        ]);
    }

    /** Admin rejects: staged files are deleted, the old data stays. */
    public function rejectPendingChanges(User $driver, ?string $note = null): void
    {
        $profile = $this->ensureProfile($driver);
        $pending = $profile->pending_changes ?? [];
        foreach (self::FILE_KEYS as $key) {
            if (! empty($pending[$key])) {
                $this->r2->delete($pending[$key]);
            }
        }
        foreach (['vehicle_image_path', 'document_path'] as $f) {
            if (! empty($pending['vehicle'][$f])) {
                $this->r2->delete($pending['vehicle'][$f]);
            }
        }
        $profile->forceFill(['pending_changes' => null, 'pending_submitted_at' => null])->save();
        $this->cache->invalidateDriverProfile((int) $driver->id);

        $note = trim((string) $note);
        $this->safePush($driver, [
            'title_en' => 'Changes not approved',
            'title_ar' => 'لم تتم الموافقة على التعديلات',
            'body_en' => $note !== '' ? "Reason: {$note}" : 'Your previous details are still active.',
            'body_ar' => $note !== '' ? "السبب: {$note}" : 'بياناتك السابقة ما زالت فعّالة.',
            'route' => '/home',
            'data' => ['type' => 'driver_changes_rejected', 'category' => 'Documents'],
        ]);
    }

    /**
     * Admin asks the driver to fix specific fields (e.g. unclear ID photo).
     *
     * @param  list<string>  $fields
     */
    public function requestChanges(User $driver, array $fields, string $note): void
    {
        $this->assertDriver($driver);
        $fields = array_values(array_intersect($fields, self::REQUESTABLE_FIELDS));
        if ($fields === []) {
            throw ApiException::make('fields_required', 'Choose at least one field to fix.', 422);
        }

        $profile = $this->ensureProfile($driver);
        $profile->forceFill([
            'verification_status' => DriverProfile::STATUS_CHANGES_REQUESTED,
            'verification_note' => trim($note),
            'requested_fields' => $fields,
            'verified_at' => null,
            'is_online' => false,
        ])->save();
        $this->cache->invalidateDriverProfile((int) $driver->id);

        $this->safePush($driver, [
            'title_en' => 'Please update your details',
            'title_ar' => 'يرجى تحديث بياناتك',
            'body_en' => trim($note) !== '' ? trim($note) : 'Some of your details need to be corrected.',
            'body_ar' => trim($note) !== '' ? trim($note) : 'بعض بياناتك تحتاج إلى تصحيح.',
            'route' => '/home',
            'data' => ['type' => 'driver_changes_requested', 'category' => 'Documents'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function applyVehicleChange(User $user, array $payload): void
    {
        $current = DriverVehicle::query()->where('user_id', $user->id)->where('is_current', true)->first();
        if ($current) {
            foreach (['vehicle_image_path', 'document_path'] as $f) {
                if (! empty($payload[$f]) && $current->{$f} && $current->{$f} !== $payload[$f]) {
                    $this->r2->delete($current->{$f});
                }
            }
        }
        DriverVehicle::query()->where('user_id', $user->id)->where('is_current', true)->update(['is_current' => false]);
        $payload['is_current'] = true;
        $same = DriverVehicle::query()->where('user_id', $user->id)->where('plate_number', $payload['plate_number'] ?? null)->first();
        if ($same) {
            $same->forceFill(array_filter($payload, fn ($v) => $v !== null))->save();
        } else {
            if ($current) {
                $payload += [
                    'vehicle_image_path' => $current->vehicle_image_path,
                    'document_path' => $current->document_path,
                ];
            }
            DriverVehicle::query()->create(array_merge($payload, ['user_id' => $user->id]));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function safePush(User $user, array $payload): void
    {
        try {
            $this->notifications->push($user, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
