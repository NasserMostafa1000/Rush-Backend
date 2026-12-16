<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Business\Exceptions\ApiException;
use App\Data\Models\DeliveryPreference;
use App\Data\Models\DeliverySpeed;
use App\Data\Models\Service;
use App\Data\Models\ServiceTransportation;

class CatalogService
{
    public function __construct(private readonly SmartCache $cache)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function services(): array
    {
        return $this->cache->remember(SmartCache::CATALOG_SERVICES, function () {
            return Service::query()
                ->orderBy('id')
                ->get()
                ->map(fn (Service $s) => $this->presentService($s))
                ->values()
                ->all();
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function deliveryPreferences(): array
    {
        return $this->cache->remember(SmartCache::CATALOG_PREFERENCES, function () {
            return DeliveryPreference::query()
                ->orderBy('id')
                ->get()
                ->map(fn (DeliveryPreference $p) => [
                    'id' => (int) $p->id,
                    'code' => $p->code,
                    'label' => $p->label,
                ])
                ->values()
                ->all();
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function deliverySpeeds(): array
    {
        return $this->cache->remember(SmartCache::CATALOG_SPEEDS, function () {
            return DeliverySpeed::query()
                ->orderBy('id')
                ->get()
                ->map(fn (DeliverySpeed $s) => [
                    'id' => (int) $s->id,
                    'code' => $s->code,
                    'label' => $s->label,
                ])
                ->values()
                ->all();
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function transportations(): array
    {
        return $this->cache->remember(SmartCache::CATALOG_TRANSPORTATIONS, function () {
            return ServiceTransportation::query()
                ->orderBy('id')
                ->get()
                ->map(fn (ServiceTransportation $t) => [
                    'id' => (int) $t->id,
                    'code' => $t->code,
                    'label' => $t->label,
                    // Old apps add this flat fee; per-vehicle km prices replaced it.
                    'surcharge_price' => '0.00',
                    'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
                ])
                ->values()
                ->all();
        });
    }

    /**
     * @param  array{standard_price?: mixed, car_price_per_km?: mixed, service_name?: mixed}  $data
     * @return array<string, mixed>
     */
    public function updateService(int $id, array $data): array
    {
        $service = Service::query()->find($id);
        if (! $service) {
            throw ApiException::make('not_found', 'Service not found.', 404);
        }

        $updates = [];
        if (array_key_exists('standard_price', $data) && $data['standard_price'] !== null) {
            $updates['standard_price'] = round((float) $data['standard_price'], 2);
        }
        if (array_key_exists('car_price_per_km', $data) && $data['car_price_per_km'] !== null) {
            $updates['car_price_per_km'] = round((float) $data['car_price_per_km'], 2);
        }
        if (array_key_exists('service_name', $data) && is_string($data['service_name']) && $data['service_name'] !== '') {
            $updates['service_name'] = $data['service_name'];
        }

        if ($updates === []) {
            throw ApiException::make('nothing_to_update', 'Provide at least one field to update.', 422);
        }

        $service->fill($updates)->save();

        $presented = $this->presentService($service->fresh());
        // Smart update: patch only this service in the warm catalog list.
        $this->cache->upsertListItem(
            SmartCache::CATALOG_SERVICES,
            (int) $presented['id'],
            $presented,
        );

        return $presented;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentService(Service $s): array
    {
        return [
            'id' => (int) $s->id,
            'code' => match ((int) $s->id) {
                Service::SEND_A_PACKAGE => 'send_package',
                Service::RECEIVE_A_PACKAGE => 'receive_package',
                Service::PERSONAL_SHOPPING => 'personal_shopping',
                Service::REQUEST_DELIVERY => 'request_delivery',
                default => 'service_'.$s->id,
            },
            'name' => $s->service_name,
            'standard_price' => $s->standard_price !== null ? (string) $s->standard_price : null,
            'car_price_per_km' => (string) ($s->car_price_per_km ?? $s->standard_price ?? '0'),
            // Rush is a flat fee now; old apps read this as the rush km rate, so it
            // mirrors the standard rate and the server adds rush_fee on top.
            'rushing_time_price' => $s->standard_price !== null ? (string) $s->standard_price : null,
            'rush_fee' => (string) \App\Business\Support\TripRules::rushFee(),
            // Fixed fee added to every order + platform fee (dashboard settings).
            'min_order_fee' => (string) \App\Business\Support\TripRules::minOrderFee(),
            'app_commission' => (string) \App\Business\Support\TripRules::appCommission(),
            'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
        ];
    }
}
