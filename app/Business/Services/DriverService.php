<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\Order;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class DriverService
{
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

        if ($updates !== []) {
            $this->applySensitiveChange($profile, $updates);
        }

        if (array_key_exists('name', $data) && $data['name'] !== null && trim((string) $data['name']) !== '') {
            $user->forceFill(['name' => trim((string) $data['name'])])->save();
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

    /**
     * @param  array<string, mixed>  $data
     * @return array{driver: array}
     */
    public function upsertVehicle(
        User $user,
        array $data,
        ?UploadedFile $vehicleImage = null,
        ?UploadedFile $document = null,
    ): array {
        $this->ensureProfile($user);

        // Flutter sends transportation name/code; persist as service_transportations.id
        $transportationId = $this->resolveTransportationId($data['transportation'] ?? null);

        $model = trim((string) ($data['model'] ?? ''));
        $plate = strtoupper(trim((string) ($data['plate_number'] ?? '')));
        if ($model === '' || $plate === '') {
            throw ApiException::make('vehicle_fields_required', 'model and plate_number are required.', 422);
        }

        $payload = [
            'service_transportation_id' => $transportationId,
            'model' => $model,
            'color' => isset($data['color']) ? (trim((string) $data['color']) ?: null) : null,
            'plate_number' => $plate,
            'is_current' => true,
        ];

        if ($vehicleImage) {
            $payload['vehicle_image_path'] = $this->r2->upload($vehicleImage, 'drivers/vehicles');
        }
        if ($document) {
            $payload['document_path'] = $this->r2->upload($document, 'drivers/vehicles');
        }

        DB::transaction(function () use ($user, $payload) {
            DriverVehicle::query()
                ->where('user_id', $user->id)
                ->where('is_current', true)
                ->update(['is_current' => false]);

            $current = DriverVehicle::query()
                ->where('user_id', $user->id)
                ->where('plate_number', $payload['plate_number'])
                ->first();

            if ($current) {
                $current->forceFill($payload)->save();
            } else {
                DriverVehicle::query()->create(array_merge($payload, ['user_id' => $user->id]));
            }
        });

        $profile = $this->ensureProfile($user);
        $this->applySensitiveChange($profile, []);
        $this->cache->invalidateDriverProfile((int) $user->id);

        return ['driver' => $this->present($user->fresh())];
    }

    /**
     * @return array{driver: array}
     */
    public function submitForReview(User $user): array
    {
        $profile = $this->ensureProfile($user);
        $missing = $this->missingRequirements($user, $profile);
        if ($missing !== []) {
            throw ApiException::make(
                'driver_profile_incomplete',
                'Driver profile is incomplete: '.implode(', ', $missing),
                422,
                ['missing' => $missing],
            );
        }

        $profile->forceFill([
            'verification_status' => DriverProfile::STATUS_UNDER_REVIEW,
            'submitted_at' => now(),
            'id_docs_draft_at' => null,
            'verification_note' => null,
        ])->save();

        $this->cache->invalidateDriverProfile((int) $user->id);
        $this->notifySubmittedForReview($user);

        return ['driver' => $this->present($user->fresh())];
    }

    /**
     * Delete abandoned national-ID draft images that were never submitted.
     *
     * @return array{purged: int}
     */
    public function purgeAbandonedIdDrafts(int $hours = 2): array
    {
        $cutoff = now()->subHours(max(1, $hours));
        $purged = 0;

        DriverProfile::query()
            ->where('verification_status', DriverProfile::STATUS_INCOMPLETE)
            ->whereNull('submitted_at')
            ->whereNotNull('id_docs_draft_at')
            ->where('id_docs_draft_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($profiles) use (&$purged): void {
                foreach ($profiles as $profile) {
                    /** @var DriverProfile $profile */
                    $this->r2->delete($profile->national_id_front_path);
                    $this->r2->delete($profile->national_id_back_path);
                    $profile->forceFill([
                        'national_id_front_path' => null,
                        'national_id_back_path' => null,
                        'id_docs_draft_at' => null,
                    ])->save();
                    $this->cache->invalidateDriverProfile((int) $profile->user_id);
                    $purged++;
                }
            });

        return ['purged' => $purged];
    }

    /**
     * @return array{driver: array}
     */
    public function setVerificationStatus(
        User $driver,
        string $status,
        ?string $note = null,
        ?string $fromStatus = null,
    ): array {
        $this->assertDriver($driver);
        $status = strtolower(trim($status));
        if (! in_array($status, [DriverProfile::STATUS_APPROVED, DriverProfile::STATUS_REJECTED, DriverProfile::STATUS_UNDER_REVIEW], true)) {
            throw ApiException::make('verification_status_invalid', 'status must be approved, rejected, or under_review.', 422);
        }

        $profile = $this->ensureProfile($driver);
        $previous = strtolower(trim((string) ($fromStatus ?? $profile->verification_status)));
        $profile->forceFill([
            'verification_status' => $status,
            'verification_note' => $note,
            'verified_at' => $status === DriverProfile::STATUS_APPROVED ? now() : null,
        ])->save();

        $this->cache->invalidateDriverProfile((int) $driver->id);

        if ($previous !== $status) {
            if ($status === DriverProfile::STATUS_APPROVED) {
                $this->notifyApproved($driver);
            } elseif ($status === DriverProfile::STATUS_REJECTED) {
                $this->notifyRejected($driver, $note);
            }
        }

        return ['driver' => $this->present($driver->fresh())];
    }

    public function present(User $user): array
    {
        $this->assertDriver($user);

        return $this->cache->remember(
            $this->cache->driverProfileKey((int) $user->id),
            fn () => $this->presentFresh($user->fresh() ?? $user),
            $this->cache->manager()->ttlFor('profile'),
        );
    }

    /**
     * Full ratings dashboard for the driver app (avg, histogram, recent comments).
     *
     * @return array{ratings: array}
     */
    public function ratings(User $user): array
    {
        $this->assertDriver($user);

        return [
            'ratings' => $this->cache->remember(
                $this->cache->driverRatingsKey((int) $user->id),
                fn () => $this->buildRatingsPayload((int) $user->id),
                $this->cache->manager()->ttlFor('profile'),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentFresh(User $user): array
    {
        $profile = $this->ensureProfile($user);
        $vehicle = DriverVehicle::query()
            ->with('transportation')
            ->where('user_id', $user->id)
            ->where('is_current', true)
            ->first();

        $ratingStats = $this->ratingStats((int) $user->id);

        return [
            'verification_status' => $profile->verification_status,
            'can_go_online' => $profile->canGoOnline(),
            'is_online' => (bool) $profile->is_online,
            'last_latitude' => $profile->last_latitude !== null ? (string) $profile->last_latitude : null,
            'last_longitude' => $profile->last_longitude !== null ? (string) $profile->last_longitude : null,
            'last_online_at' => optional($profile->last_online_at)?->toIso8601String(),
            'verification_note' => $profile->verification_note,
            'submitted_at' => optional($profile->submitted_at)?->toIso8601String(),
            'verified_at' => optional($profile->verified_at)?->toIso8601String(),
            'national_id_number' => $profile->national_id_number,
            'national_id_front_path' => $profile->national_id_front_path,
            'national_id_front_url' => $this->r2->url($profile->national_id_front_path),
            'national_id_back_path' => $profile->national_id_back_path,
            'national_id_back_url' => $this->r2->url($profile->national_id_back_path),
            'personal_photo_path' => $profile->personal_photo_path ?: $user->profile_image_path,
            'personal_photo_url' => $this->r2->url($profile->personal_photo_path ?: $user->profile_image_path),
            'driving_license_front_path' => $profile->driving_license_front_path ?: $user->license_image_path,
            'driving_license_front_url' => $this->r2->url($profile->driving_license_front_path ?: $user->license_image_path),
            'emergency_contact_name' => $profile->emergency_contact_name,
            'emergency_contact_phone' => $profile->emergency_contact_phone,
            'bank_name' => $profile->bank_name,
            'iban' => $profile->iban,
            'ziina_payment_link' => $profile->ziina_payment_link,
            'service_area' => $profile->service_area,
            'rating' => $ratingStats['average'],
            'ratings_count' => $ratingStats['count'],
            'missing_requirements' => $this->missingRequirements($user, $profile),
            'vehicle' => $vehicle ? [
                'id' => $vehicle->id,
                'transportation_id' => (int) $vehicle->service_transportation_id,
                'transportation' => $vehicle->transportation?->code,
                'model' => $vehicle->model,
                'color' => $vehicle->color,
                'plate_number' => $vehicle->plate_number,
                'vehicle_image_path' => $vehicle->vehicle_image_path,
                'vehicle_image_url' => $this->r2->url($vehicle->vehicle_image_path),
                'document_path' => $vehicle->document_path,
                'document_url' => $this->r2->url($vehicle->document_path),
            ] : null,
        ];
    }

    /**
     * @return array{average: float|null, count: int}
     */
    private function ratingStats(int $driverUserId): array
    {
        $row = Order::query()
            ->where('driver_id', $driverUserId)
            ->whereNotNull('rating')
            ->selectRaw('COUNT(*) as cnt, AVG(rating) as avg_rating')
            ->first();

        $count = (int) ($row->cnt ?? 0);
        if ($count === 0) {
            return ['average' => null, 'count' => 0];
        }

        return [
            'average' => round((float) $row->avg_rating, 2),
            'count' => $count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRatingsPayload(int $driverUserId): array
    {
        $stats = $this->ratingStats($driverUserId);
        $distribution = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
        $rows = Order::query()
            ->where('driver_id', $driverUserId)
            ->whereNotNull('rating')
            ->selectRaw('rating, COUNT(*) as cnt')
            ->groupBy('rating')
            ->pluck('cnt', 'rating');
        foreach ($rows as $star => $cnt) {
            $s = (int) $star;
            if (isset($distribution[$s])) {
                $distribution[$s] = (int) $cnt;
            }
        }

        $recent = Order::query()
            ->with(['user', 'details'])
            ->where('driver_id', $driverUserId)
            ->whereNotNull('rating')
            ->orderByDesc('updated_at')
            ->limit(20)
            ->get();

        $appreciate = ['Friendly' => 0, 'On time' => 0, 'Careful' => 0];
        $feedback = [];
        foreach ($recent as $order) {
            $comment = trim((string) ($order->rating_comment ?? ''));
            $lower = mb_strtolower($comment);
            if ($lower !== '') {
                if (str_contains($lower, 'friend') || str_contains($lower, 'polite') || str_contains($lower, 'لطيف')) {
                    $appreciate['Friendly']++;
                }
                if (str_contains($lower, 'time') || str_contains($lower, 'quick') || str_contains($lower, 'fast') || str_contains($lower, 'سريع')) {
                    $appreciate['On time']++;
                }
                if (str_contains($lower, 'care') || str_contains($lower, 'condition') || str_contains($lower, 'perfect') || str_contains($lower, 'حريص')) {
                    $appreciate['Careful']++;
                }
            }

            $customer = $order->user?->name
                ?: ($order->details->first()?->receiver_name ?? 'Customer');
            $short = $this->shortCustomerName((string) $customer);
            $feedback[] = [
                'order_id' => $order->id,
                'customer_name' => $short,
                'rating' => (int) $order->rating,
                'comment' => $comment !== '' ? $comment : null,
                'created_at' => optional($order->updated_at ?? $order->delivered_at)?->utc()->toIso8601String(),
                'verified_delivery' => true,
            ];
        }

        $tags = [];
        foreach ($appreciate as $label => $count) {
            if ($count > 0) {
                $tags[] = ['label' => $label, 'count' => $count];
            }
        }

        return [
            'average' => $stats['average'],
            'count' => $stats['count'],
            'distribution' => [
                ['stars' => 5, 'count' => $distribution[5]],
                ['stars' => 4, 'count' => $distribution[4]],
                ['stars' => 3, 'count' => $distribution[3]],
                ['stars' => 2, 'count' => $distribution[2]],
                ['stars' => 1, 'count' => $distribution[1]],
            ],
            'appreciation' => $tags,
            'recent' => $feedback,
            'tip' => 'Helpful tip: send an arrival message before ringing the bell. A recent customer asked for a heads-up.',
        ];
    }

    private function shortCustomerName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        if ($parts === [] || $parts[0] === '') {
            return 'Customer';
        }
        if (count($parts) === 1) {
            return $parts[0];
        }

        return $parts[0].' '.mb_strtoupper(mb_substr($parts[array_key_last($parts)], 0, 1)).'.';
    }

    /**
     * Reuses {@see CatalogService::transportations()} so customer/driver/admin
     * share one frozen transportation JSON shape.
     *
     * @return list<array<string, mixed>>
     */
    public function listTransportations(): array
    {
        return $this->catalog->transportations();
    }

    /**
     * @param  array{surcharge_price?: mixed, label?: mixed}  $data
     * @return array<string, mixed>
     */
    public function updateTransportation(int $id, array $data): array
    {
        $row = ServiceTransportation::query()->find($id);
        if (! $row) {
            throw \App\Business\Exceptions\ApiException::make('not_found', 'Transportation not found.', 404);
        }

        $updates = [];
        if (array_key_exists('surcharge_price', $data) && $data['surcharge_price'] !== null) {
            $updates['surcharge_price'] = round((float) $data['surcharge_price'], 2);
        }
        if (array_key_exists('label', $data) && is_string($data['label']) && $data['label'] !== '') {
            $updates['label'] = $data['label'];
        }
        if ($updates === []) {
            throw \App\Business\Exceptions\ApiException::make('nothing_to_update', 'Provide at least one field to update.', 422);
        }

        $row->fill($updates)->save();

        // CatalogCacheObserver also patches transportations; return shape unchanged.
        return [
            'id' => (int) $row->id,
            'code' => $row->code,
            'label' => $row->label,
            'surcharge_price' => (string) $row->surcharge_price,
            'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
        ];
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

    private function notifySubmittedForReview(User $user): void
    {
        try {
            $this->notifications->push($user, [
                'title_en' => 'Waiting for approval',
                'title_ar' => 'في انتظار القبول',
                'body_en' => 'Your registration is complete and under review. We will send you a notification once you are approved.',
                'body_ar' => 'تم إكمال تسجيلك وهو قيد المراجعة الآن. سيتم إرسال إشعار لك عند قبول حسابك.',
                'route' => '/home',
                'data' => [
                    'type' => 'driver_under_review',
                    'category' => 'Documents',
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifyApproved(User $driver): void
    {
        try {
            $this->notifications->push($driver, [
                'title_en' => "You're verified",
                'title_ar' => 'حسابك اتوافق عليه',
                'body_en' => "Your documents are approved. You're ready to go online.",
                'body_ar' => 'مستنداتك اتوافقت. تقدر تروح أونلاين.',
                'route' => '/home',
                'data' => [
                    'type' => 'driver_approved',
                    'category' => 'Documents',
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function notifyRejected(User $driver, ?string $note = null): void
    {
        $note = trim((string) $note);
        $bodyEn = $note !== ''
            ? "Your documents were not approved. Reason: {$note}"
            : 'Your documents were not approved. Please update your documents and resubmit.';
        $bodyAr = $note !== ''
            ? "مستنداتك لم تُقبل. السبب: {$note}"
            : 'مستنداتك لم تُقبل. حدّث المستندات وأعد الإرسال.';

        try {
            $this->notifications->push($driver, [
                'title_en' => 'Verification update',
                'title_ar' => 'تحديث التحقق',
                'body_en' => $bodyEn,
                'body_ar' => $bodyAr,
                'route' => '/home',
                'data' => [
                    'type' => 'driver_rejected',
                    'category' => 'Documents',
                ],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @return list<string>
     */
    private function missingRequirements(User $user, DriverProfile $profile): array
    {
        $missing = [];
        if (blank($user->name)) {
            $missing[] = 'name';
        }
        if (blank($profile->national_id_number)) {
            $missing[] = 'national_id_number';
        }
        if (blank($profile->national_id_front_path)) {
            $missing[] = 'national_id_front';
        }
        if (blank($profile->national_id_back_path)) {
            $missing[] = 'national_id_back';
        }
        if (blank($profile->personal_photo_path) && blank($user->profile_image_path)) {
            $missing[] = 'personal_photo';
        }
        if (blank($profile->driving_license_front_path) && blank($user->license_image_path)) {
            $missing[] = 'driving_license_front';
        }
        // Emergency contact fields are optional during onboarding.

        $vehicle = DriverVehicle::query()
            ->where('user_id', $user->id)
            ->where('is_current', true)
            ->first();
        if (! $vehicle) {
            $missing[] = 'vehicle';
        } else {
            if (blank($vehicle->model)) {
                $missing[] = 'vehicle.model';
            }
            if (blank($vehicle->plate_number)) {
                $missing[] = 'vehicle.plate_number';
            }
            if (! $vehicle->service_transportation_id) {
                $missing[] = 'vehicle.transportation';
            }
        }

        return $missing;
    }

    private function resolveTransportationId(mixed $value): int
    {
        if ($value === null || $value === '') {
            throw ApiException::make('transportation_required', 'transportation is required (car or motorcycle).', 422);
        }

        $name = strtolower(trim((string) $value));
        $row = ServiceTransportation::query()
            ->where(function ($q) use ($name) {
                $q->where('code', $name)
                    ->orWhereRaw('LOWER(label) = ?', [$name]);
            })
            ->first();

        if (! $row) {
            throw ApiException::make(
                'transportation_invalid',
                'transportation must be a valid name/code from service_transportations (car|motorcycle).',
                422,
            );
        }

        return (int) $row->id;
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
