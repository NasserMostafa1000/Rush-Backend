<?php

namespace App\Business\Services\Concerns;

use App\Business\Exceptions\ApiException;
use App\Business\Services\CatalogService;use App\Data\Models\DriverVehicle;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Driver vehicle and transportation type updates.
 */
trait ManagesDriverVehicle
{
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

        $profile = $this->ensureProfile($user);
        if ($this->stagesChanges($profile)) {
            // Approved driver: vehicle change waits for the admin.
            unset($payload['is_current']);
            $this->stageChanges($user, $profile, ['vehicle' => $payload]);

            return ['driver' => $this->present($user->fresh())];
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
}
