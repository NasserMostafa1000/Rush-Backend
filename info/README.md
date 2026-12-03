# Rush Backend

Laravel 11 API with 3-tier layout matching NAD style:

- `app/Presentation` — HTTP controllers
- `app/Business` — services, auth factory/providers, exceptions, **Presenters**
- `app/Data/Models` — Eloquent models

### Flutter / mobile contract lock

API JSON shapes for the customer app are **frozen** in reusable presenters:

- `App\Business\Presenters\UserApiPresenter`
- `App\Business\Presenters\OrderApiPresenter`

Reuse these from services/admin/exporters. Do **not** rename keys, change money from strings to numbers, or alter nesting without a coordinated Flutter release. Contract tests: `tests/Feature/Auth/MobileContractAuthTest.php`, `tests/Feature/Order/MobileContractOrderTest.php`.

### Smart in-memory cache

`App\Business\Cache\SmartCache` keeps hot catalog + order payloads in **process memory** and the Laravel cache store.

| Data | Read | Smart write |
|------|------|-------------|
| Services / transportations / loyalty | `remember` | Admin Filament / `CatalogService::update*` **patches one item** (does not flush whole catalog) |
| Order by id | `getOrder` | Create / status change / rate updates **that order only** |
| User order lists (warm first page) | `remember` list key | New order **prepends** into warm active list; status change **patches / moves** active↔history |

Config: `RUSH_CACHE_ENABLED`, `RUSH_CACHE_TTL` (see `config/rush.php`). Prefer `CACHE_STORE=redis` (or APCu) in production for shared memory across workers.

## Quick start

```bash
cd Backend
composer install
cp .env.example .env   # if needed
php artisan key:generate
# Configure PostgreSQL in .env then:
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8010
```

Open Swagger: http://127.0.0.1:8010/docs

Live server (dashboard, API, admin/customer/store accounts, APK): see [LIVE_DEPLOYMENT.md](./LIVE_DEPLOYMENT.md).

## Tests

```bash
php artisan test
```

## Auth design

`AuthService::register(...)` / `AuthService::login(...)` delegate to
`AuthProviderFactory` which returns `GoogleAuthProvider`, `AppleAuthProvider`,
or `PhoneAuthProvider`. Preferred language defaults to **en** for notification localization.
