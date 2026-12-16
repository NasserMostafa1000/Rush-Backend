<?php

namespace App\Business\Services\Concerns;

use App\Data\Models\DriverProfile;
use App\Data\Models\DriverVehicle;
use App\Data\Models\Order;
use App\Data\Models\User;

/**
 * Driver profile and ratings payloads.
 */
trait BuildsDriverProfile
{
    public function present(User $user): array
    {
        $this->assertDriver($user);

        $profile = $this->cache->remember(
            $this->cache->driverProfileKey((int) $user->id),
            fn () => $this->presentFresh($user->fresh() ?? $user),
            $this->cache->manager()->ttlFor('profile'),
        );

        // Never cached: on a Rush order or with a full Standard queue the
        // driver is offline for new offers until orders end.
        $busy = $user->activeDriverOrders()->exists();
        $takes = ! $busy || \App\Business\Support\DriverQueue::acceptsOffers($user);

        return array_merge($profile, [
            'has_active_order' => $busy,
            'accepts_offers' => $takes,
            'queue_max' => \App\Business\Support\DriverQueue::max(),
            'is_online' => $profile['is_online'] && $takes,
        ]);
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
            'requested_fields' => $profile->requested_fields ?? [],
            'has_pending_changes' => ! empty($profile->pending_changes),
            'pending_submitted_at' => optional($profile->pending_submitted_at)?->toIso8601String(),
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
}
