<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;

/**
 * Driver review, approval and related notifications.
 */
trait ManagesDriverVerification
{
    /**
     * @return array{driver: array}
     */
    public function submitForReview(User $user): array
    {
        $profile = $this->ensureProfile($user);
        $wasRejected = $profile->verification_status === DriverProfile::STATUS_REJECTED;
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
            'requested_fields' => null,
        ])->save();

        $this->cache->invalidateDriverProfile((int) $user->id);
        $this->notifySubmittedForReview($user);
        $this->notifyAdminsDriverSubmitted($user, $wasRejected);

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

    /** Tell every admin that a driver is waiting for review (again, after a rejection). */
    private function notifyAdminsDriverSubmitted(User $driver, bool $resubmitted): void
    {
        $name = trim((string) ($driver->name ?? '')) ?: (string) $driver->phone;
        $payload = $resubmitted
            ? [
                'title_en' => 'Driver resubmitted documents',
                'title_ar' => 'سائق أعاد إرسال بياناته',
                'body_en' => "{$name} updated the data after the rejection and sent it for review.",
                'body_ar' => "قام {$name} بتحديث بياناته بعد الرفض وأرسلها للمراجعة.",
            ]
            : [
                'title_en' => 'New driver waiting for review',
                'title_ar' => 'سائق جديد بانتظار المراجعة',
                'body_en' => "{$name} completed the registration and is waiting for review.",
                'body_ar' => "أكمل {$name} التسجيل وهو بانتظار المراجعة.",
            ];
        $payload['route'] = '/admin/drivers';
        $payload['data'] = [
            'type' => $resubmitted ? 'driver_resubmitted' : 'driver_submitted',
            'category' => 'Drivers',
            'driver_id' => $driver->public_id,
        ];

        User::query()
            ->where('user_role_id', \App\Data\Models\UserRole::ADMIN)
            ->each(function (User $admin) use ($payload): void {
                try {
                    $this->notifications->push($admin, $payload);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }

    private function notifyApproved(User $driver): void
    {
        try {
            $this->notifications->push($driver, [
                'title_en' => "You're verified",
                'title_ar' => 'تم اعتماد حسابك',
                'body_en' => "Your documents are approved. You're ready to go online.",
                'body_ar' => 'تم اعتماد مستنداتك. يمكنك الآن الاتصال واستقبال الطلبات.',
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
}
