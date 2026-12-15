<?php

namespace App\Business\Services;

use App\Business\Exceptions\ApiException;
use App\Data\Models\SavedAddress;
use App\Data\Models\Service;
use App\Data\Models\User;

class SavedAddressService
{
    public function listFor(User $user): array
    {
        return [
            'addresses' => SavedAddress::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (SavedAddress $a) => $this->present($a))
                ->values()
                ->all(),
        ];
    }

    public function create(User $user, array $data): array
    {
        $address = SavedAddress::query()->create([
            'user_id' => $user->id,
            'label' => strtolower((string) $data['label']),
            'address' => $data['address'],
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            'building_name' => $data['building_name'] ?? null,
            'apartment_number' => $data['apartment_number'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        return ['address' => $this->present($address)];
    }

    public function update(User $user, int $id, array $data): array
    {
        $address = $this->findOwned($user, $id);
        $address->forceFill(array_filter([
            'label' => isset($data['label']) ? strtolower((string) $data['label']) : null,
            'address' => $data['address'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'notes' => $data['notes'] ?? null,
        ], fn ($v) => $v !== null))->save();

        return ['address' => $this->present($address->fresh())];
    }

    public function delete(User $user, int $id): array
    {
        $this->findOwned($user, $id)->delete();

        return ['ok' => true];
    }

    /**
     * After an order: keep the customer's own side (pickup when sending,
     * drop-off when receiving or shopping) as a saved address. Skips places
     * already saved (same spot, same flat/office) and never fails the order.
     *
     * @param  array<int, array<string, mixed>>  $details
     */
    public function rememberFromOrder(User $user, int $serviceId, array $details): void
    {
        // Several orders share one pickup (the store), so that is the own place.
        $side = count($details) === 1
            && in_array($serviceId, [Service::RECEIVE_A_PACKAGE, Service::PERSONAL_SHOPPING], true)
            ? 'dropoff' : 'pickup';

        foreach ($details as $row) {
            try {
                $lat = $row["{$side}_latitude"] ?? null;
                $lng = $row["{$side}_longitude"] ?? null;
                $address = trim((string) ($row["{$side}_address"] ?? ''));
                if (! is_numeric($lat) || ! is_numeric($lng) || $address === '') {
                    continue;
                }
                $apartment = trim((string) ($row["{$side}_apartment_number"] ?? '')) ?: null;

                $exists = SavedAddress::query()
                    ->where('user_id', $user->id)
                    ->whereBetween('latitude', [$lat - 0.0003, $lat + 0.0003])
                    ->whereBetween('longitude', [$lng - 0.0003, $lng + 0.0003])
                    ->where(fn ($q) => $apartment === null
                        ? $q->whereNull('apartment_number')
                        : $q->where('apartment_number', $apartment))
                    ->exists();
                if ($exists || SavedAddress::query()->where('user_id', $user->id)->count() >= 30) {
                    continue;
                }

                $type = $row["{$side}_place_type"] ?? null;
                SavedAddress::query()->create([
                    'user_id' => $user->id,
                    'label' => in_array($type, ['home', 'work'], true) ? $type : 'other',
                    'address' => mb_substr($address, 0, 255),
                    'building_name' => mb_substr(trim((string) ($row["{$side}_building_name"] ?? '')), 0, 120) ?: null,
                    'apartment_number' => $apartment === null ? null : mb_substr($apartment, 0, 40),
                    'latitude' => $lat,
                    'longitude' => $lng,
                ]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function findOwned(User $user, int $id): SavedAddress
    {
        $address = SavedAddress::query()
            ->where('user_id', $user->id)
            ->where('id', $id)
            ->first();

        if (! $address) {
            throw ApiException::make('not_found', 'Address not found.', 404);
        }

        return $address;
    }

    private function present(SavedAddress $a): array
    {
        return [
            'id' => $a->id,
            'label' => $a->label,
            'address' => $a->address,
            'latitude' => (string) $a->latitude,
            'longitude' => (string) $a->longitude,
            'building_name' => $a->building_name,
            'apartment_number' => $a->apartment_number,
            'notes' => $a->notes,
            'created_at' => $a->created_at?->utc()->toIso8601String(),
        ];
    }
}
