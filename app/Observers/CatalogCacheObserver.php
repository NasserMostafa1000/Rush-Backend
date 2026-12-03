<?php

namespace App\Observers;

use App\Business\Cache\SmartCache;
use App\Business\Services\CatalogService;
use App\Data\Models\DeliveryPreference;
use App\Data\Models\DeliverySpeed;
use App\Data\Models\Service;
use App\Data\Models\ServiceTransportation;

/**
 * Admin Filament (and any Eloquent write) → smart catalog cache updates.
 */
class CatalogCacheObserver
{
    public function __construct(
        private readonly SmartCache $cache,
        private readonly CatalogService $catalog,
    ) {
    }

    public function saved(Service|ServiceTransportation|DeliveryPreference|DeliverySpeed $model): void
    {
        if ($model instanceof Service) {
            $item = $this->catalog->presentService($model->fresh() ?? $model);
            $this->cache->upsertListItem(
                SmartCache::CATALOG_SERVICES,
                (int) $item['id'],
                $item,
                'id',
                prependIfMissing: false,
            );

            return;
        }

        if ($model instanceof ServiceTransportation) {
            $item = [
                'id' => (int) $model->id,
                'code' => $model->code,
                'label' => $model->label,
                'surcharge_price' => $model->surcharge_price !== null
                    ? (string) $model->surcharge_price
                    : '0.00',
                'currency' => strtoupper((string) config('services.stripe.currency', 'aed')),
            ];
            $this->cache->upsertListItem(
                SmartCache::CATALOG_TRANSPORTATIONS,
                (int) $item['id'],
                $item,
            );

            return;
        }

        if ($model instanceof DeliveryPreference) {
            $this->cache->forget(SmartCache::CATALOG_PREFERENCES);

            return;
        }

        if ($model instanceof DeliverySpeed) {
            $this->cache->forget(SmartCache::CATALOG_SPEEDS);
        }
    }

    public function deleted(Service|ServiceTransportation|DeliveryPreference|DeliverySpeed $model): void
    {
        if ($model instanceof Service) {
            $this->cache->removeListItem(SmartCache::CATALOG_SERVICES, (int) $model->id);

            return;
        }
        if ($model instanceof ServiceTransportation) {
            $this->cache->removeListItem(SmartCache::CATALOG_TRANSPORTATIONS, (int) $model->id);

            return;
        }
        if ($model instanceof DeliveryPreference) {
            $this->cache->forget(SmartCache::CATALOG_PREFERENCES);

            return;
        }
        $this->cache->forget(SmartCache::CATALOG_SPEEDS);
    }
}
