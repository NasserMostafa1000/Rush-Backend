# Rush Filament Admin — Page Guide

URL: `/admin` · Code: `app/Filament/` · Provider: `app/Providers/Filament/AdminPanelProvider.php`  
Custom CSS: `public/css/rush-admin.css` · Help helper: `app/Filament/Support/RushHelp.php` + `Field::rushHelp()` macro

---

## Localization EN / AR (added)

- Switcher: **EN / ع** in the top bar (and on the login screen) + user menu items.
- Session key: `admin_locale` · route: `GET /admin/locale/{en|ar}` (`admin.locale`).
- Middleware `SetAdminLocale` sets Laravel locale on every admin request → Filament UI (RTL for Arabic), validation errors, and auth messages follow the current language.
- Custom labels: `lang/en/admin.php` + `lang/ar/admin.php` (nav, groups, models, fields).
- Arabic validation: `lang/ar/validation.php` (required / email / … + attribute names).
- Trait `HasTranslatedNavigation` on all resources; Dashboard & Platform settings titles translate too.
- SPA mode enabled for smoother page navigation after language switch (full reload still happens on locale change for RTL).

## Branding & UX (added)

### Figma colors (same as customer Flutter app)
| Token | Hex | Usage |
|--------|-----|--------|
| Primary | `#6B9608` | Buttons, links, active nav, charts |
| Primary soft / tint | `#F1F6E3` / `#E2EDC4` | Light sidebar / hover |
| Background (light) | `#FAFBF7` | Main content |
| Secondary / warning | `#F59E0B` | Warnings |
| Success | `#16A34A` | Success states |
| Danger | `#DC2626` | Errors / reject |
| Dark bg / surface | `#0E120A` / `#161B10` | Dark mode panels |

### Dark mode readability
- Dark mode text (tables, forms, stats, sidebar, inputs, badges) is forced to **white / light gray** so data does not disappear on dark backgrounds.
- Light mode keeps olive headings and soft green surfaces.
- Toggle theme from the Filament user menu (sun/moon). Hard-refresh (`Ctrl+F5`) after CSS changes.

### Bilingual field help (`!` icon)
- Every form field uses `->rushHelp('EN…', 'AR…')`.
- Hover the exclamation icon next to the label to see:
  ```
  EN: …
  AR: …
  ```
- Macro registered in `AppServiceProvider` on `Filament\Forms\Components\Field`.

### Route keys
- User / Customer / Store / Driver view+edit URLs use `public_id` (ULID), matching the model’s `getRouteKeyName()`.

---

## Overview

### Dashboard (`/admin`)
- **Stats cards:** customers / stores / drivers / admins, orders (active · delivered · cancelled), revenue + tips + driver pay (delivered), drivers online + pending verification + open tickets + pending payouts.
- **Charts:** orders last 14 days (olive line), users by role (doughnut), orders by status (bar).
- Widgets live in `app/Filament/Widgets/`.
- **Change password:** user menu → **Change password** (`/admin/change-password`) — current + new + confirm for the signed-in admin.

---

## People

### All users (`/admin/users`)
Every account in `users` (all roles).
- **Columns:** id, public_id, name, email, phone, role, auth provider, language, loyalty points, location, last login.
- **Filters:** role, auth provider, language, has GPS, verified phone.
- **Actions:** view · edit · create · delete.
- **Form fields:** role, name/email/phone/password, language, auth provider, push, invite/loyalty, GPS, license/profile image paths (each with EN/AR `!` help).

### Customers (`/admin/customers`)
Users with role `personal` only.
- Same profile fields as above (no role picker).
- Extra: orders count.
- Filters: auth, language, GPS, verified phone.

### Stores (`/admin/stores`)
Users with role `store` only.
- Same profile fields + license image path (R2).
- Extra filter: has license.
- Orders count.

### Drivers (`/admin/drivers`)
Users with role `driver` only.
- **Table:** verification status, online, vehicle type (car/motorcycle), model/color/plate, service area, IBAN.
- **Filters:** verification, online, vehicle type, auth provider, has vehicle.
- **Actions:** Approve · Reject (with note) · view · edit.
- **Form:** user account + full driver profile (national ID, docs paths, bank, emergency, location, verification) with EN/AR help.
- **Relation:** Vehicles (type, model, color, plate, current flag, image/document paths).

---

## Operations

### Orders (`/admin/orders`)
- **Columns:** id, customer, driver, service, status, payment method, totals, COD, rating, timestamps.
- **Filters:** status, payment method, service, cash settlement, has driver, COD pending.
- **Actions:** Settle COD · view · edit (no create).
- **View relations:**
  - Order details / stops (store, addresses, sender/receiver, package, coords, speed/preference) — forms have EN/AR help.
  - Payments.
  - Status timeline.

### Promo codes (`/admin/promo-codes`)
Create/edit/delete codes: type (fixed/percent), value, max redemptions, active, start/expiry.  
Every field has an EN/AR `!` tooltip (code, type, value, limits, dates).

### Support tickets (`/admin/support-tickets`)
Read ticket + update status (`open` / `in_progress` / `resolved` / `closed`) and admin note. Filter by status / issue type. Fields have EN/AR help.

---

## Finance

### Payouts (`/admin/payout-requests`)
Driver payout requests.
- **Actions:** Approve · Mark paid · Reject (with note).
- Filters by status.
- Form fields documented with EN/AR help.

### Payments (`/admin/payments`)
Stripe/cash payment rows (read-only): provider, method, status, amount, refunds, paid_at (+ EN/AR help on view).

### Driver wallets (`/admin/driver-wallets`)
Balance, pending payout, available amount (read-only, with EN/AR help).

---

## Catalog & Settings

### Services (`/admin/services`)
Edit catalog prices: `service_name`, `standard_price`, `rushing_time_price` (no create/delete). EN/AR help on each field.

### Platform settings (`/admin/platform-settings`)
- Loyalty: AED per point, invite reward points, min completed orders for invite.
- Driver earnings per delivery.
- **Order offer timeout** — minutes to wait for a driver before cancel + refund.
- **Offer renotify minutes** — how often to re-notify nearby drivers.
- All fields have EN/AR `!` tooltips.

---

## Login / admin user
Only users with role `admin` and a password can access the panel.  
Create/update one:

```bash
php artisan rush:create-admin --email=admin@rush.local --password=password
```

Default local credentials (if created with defaults): `admin@rush.local` / `password`

---

## File map

| Path | Purpose |
|------|---------|
| `app/Filament/Pages/` | Dashboard, PlatformSettings |
| `app/Filament/Resources/` | Users, Customers, Stores, Drivers, Orders, Promo, Tickets, Payouts, Payments, Wallets, Services |
| `app/Filament/Widgets/` | Stats + charts |
| `app/Filament/Support/` | `UserResourceSchema`, `RushHelp` |
| `public/css/rush-admin.css` | Brand + dark-mode text fixes |
| `app/Console/Commands/CreateAdminUser.php` | `rush:create-admin` |
