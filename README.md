# Rush Backend

Backend API and admin panel for the **Rush** delivery platform.

Built with **Laravel 11**, **Filament** admin, and **Laravel Sanctum** authentication.

## Architecture

Three-tier layout:

| Layer | Path | Responsibility |
|---|---|---|
| Presentation | `app/Presentation` | HTTP / API controllers |
| Business | `app/Business` | Services, auth providers, domain logic |
| Data | `app/Data/Models` | Eloquent models |

## Features

- Customer, driver, and store APIs
- Orders, payments (Stripe), wallets, and payouts
- Catalog, promo codes, loyalty invites
- Push notifications and device tokens
- Filament admin panel (EN / AR)
- OpenAPI / Swagger docs

## Quick start

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Configure the database in `.env`, then:

```bash
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8010
```

- API / Swagger: http://127.0.0.1:8010/docs  
- Admin panel: http://127.0.0.1:8010/admin  

## Tests

```bash
php artisan test
```

## Auth

`AuthService` uses `AuthProviderFactory` with:

- Google
- Apple
- Phone

Preferred language defaults to **en** for notification localization.

## Docs

- `info/API.md` — API notes
- `info/FILAMENT_ADMIN.md` — admin panel notes
- `docs/openapi.yaml` — OpenAPI spec

## Repository

Private repo: [Project-Rush-app/rush-backend](https://github.com/Project-Rush-app/rush-backend)
