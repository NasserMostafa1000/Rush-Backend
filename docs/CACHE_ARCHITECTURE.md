# Rush Multi-Level Cache Architecture

## Layers

| Level | Store | Scope |
|-------|--------|--------|
| **L1** | APCu when available, else process array | Per PHP worker (APCu shared across FPM) |
| **L2** | Redis (`CACHE_STORE=redis`) / configured store | Shared across servers & workers |
| **L3** | PostgreSQL | Source of truth |

**Read-through:** `CacheManager::remember()` → L1 → L2 → callback(DB) → populate L1+L2.

## API (`CacheManager`)

`get` · `set` · `remember` · `forget` · `forgetMany` · `flushByTag` · `invalidate` · `lock`

Domain helpers remain on `SmartCache` (catalogs, order list patching).

## Never cache

`wallet_balance`, `payout`, `payment`, `order_accept`, `order_assign`, `cod_settlement` — `assertCacheable()` rejects these tags.

Driver live locations use short TTL / GEO path (`rush:geo:*`) and the existing 4s broadcast throttle — **not** used for accept/assign decisions.

## Invalidation

1. Local L1 + L2 forget after successful writes  
2. Tag flush via `rush:tag:{name}` index  
3. Redis pub/sub `rush:cache:invalidate` for L1 fan-out  
4. **Transactional outbox** (`cache_invalidation_outbox`) when inside a DB transaction — drain with `php artisan rush:cache-outbox-drain`

## Protection

- **Stampede:** cache locks around `remember()`  
- **Penetration:** optional negative sentinel  
- **Avalanche:** TTL jitter (`ttl_jitter_percent`)  
- **Redis down:** L1 + DB fallback; metrics `redis_fallback`

## Warming & metrics

```bash
php artisan rush:cache-warm
php artisan rush:cache-outbox-drain
GET /api/v1/admin/cache/metrics   # sanctum + admin
```

## Config

See `config/rush_cache.php`. Production: `CACHE_STORE=redis`, enable APCu (`RUSH_CACHE_L1=apcu`).

## Acceptance notes

Installing Redis alone is **not** enough. This stack wires business catalogs/orders through `SmartCache`/`CacheManager`, blocks unsafe domains, and exposes metrics for hit ratio / fallbacks.
