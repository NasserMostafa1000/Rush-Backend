# Rush API

Base URL: `http://127.0.0.1:8010/api/v1`  
Swagger: `http://127.0.0.1:8010/docs`

## Catalog (public — Flutter totals)

Flutter computes order totals from service prices. Backend does **not** reprice; it stores the client-sent `subtotal`/`total`.

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| GET | `/services` | no | `id`, `code`, `name`, `standard_price`, `rushing_time_price`, `currency` |
| GET | `/delivery-preferences` | no | Call on arrival / Don't knock / … |
| GET | `/delivery-speeds` | no | `standard` \| `rush` |
| GET | `/transportations` | no | `car` \| `motorcycle` + `surcharge_price` (AED) |
| PATCH | `/admin/services/{id}` | Admin | update prices / name |
| PATCH | `/admin/transportations/{id}` | Admin | update vehicle `surcharge_price` / label |

## Auth

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| POST | `/auth/register` | no | `login_provider_name`, `token?`, `otp_token?`, `phone`, `user_type`, `preferred_language?`, `invite_code?`, `license_image?` (required for **store**), `latitude?`, `longitude?`. Phone registration sends the Firebase phone token in `token`. Social registration sends the provider token in `token` and the Firebase phone token in `otp_token`. |
| POST | `/auth/login` | no | phone and social login require the SMS-verified phone. Social login sends `token` (provider) and `otp_token` (Firebase phone ID token). Missing accounts return `account_not_found`. Drivers should send `latitude`/`longitude` on open/login |
| GET | `/auth/me` | Bearer | full profile (`driver` + `location` when available) |
| POST | `/auth/logout` | Bearer | |
| PATCH | `/auth/language` | Bearer | `en` / `ar` |
| PATCH | `/auth/profile` | Bearer | Edit Profile (Figma): name/email/phone/language/push toggle |
| POST | `/auth/profile` | Bearer | Same + `profile_image` multipart (Change photo) |
| PUT/PATCH/POST | `/auth/password` | Bearer | Set/change password. Body: `password`, `password_confirmation`, and `current_password` when `has_password=true`. Profile includes `has_password`. |
| PATCH | `/auth/location` | Bearer | `{ latitude, longitude }` → stores GPS + H3 hex on `users` (syncs driver_profiles) |
| POST | `/auth/device-tokens` | Bearer | register FCM/APNs token `{ token, platform?, device_name? }` |
| DELETE | `/auth/device-tokens` | Bearer | body `{ token }` |
| GET/POST | `/addresses` | Bearer | Saved addresses (Home/Work/Other) |
| PATCH/DELETE | `/addresses/{id}` | Bearer | Update/delete saved address |

`user_type`: `personal` | `store` | `driver`  
Store/company registration **requires** `license_image` (Cloudflare R2).  
Driver registration creates `driver_profiles` (`incomplete`); complete via Driver APIs below.

## Driver (Figma Captain)

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| GET | `/transportations` | no | vehicle types from `service_transportations` (`id`, `code`, `label`) |
| GET | `/driver/profile` | Driver | onboarding status + vehicle + missing_requirements |
| PATCH | `/driver/profile` | Driver | national_id, emergency contacts, bank/iban/ziina, service_area, name |
| POST | `/driver/documents` | Driver | multipart: `national_id_front`, `national_id_back`, `personal_photo`, `driving_license_front` → R2 |
| PUT/POST | `/driver/vehicle` | Driver | **`transportation`** name/code (`car`\|`motorcycle`) — backend maps to `service_transportations.id` + model + plate + color + optional images |
| POST | `/driver/submit` | Driver | → `under_review` (requires identity + docs + vehicle + emergency) |
| POST | `/admin/drivers/{public_id}/verify` | Admin | `{ status: approved\|rejected\|under_review, note? }` |
| PATCH | `/driver/online` | Driver | `{ is_online, latitude?, longitude? }` — requires approved + vehicle; also updates `users.h3_index` |
| GET | `/driver/orders/available` | Driver | nearby `awaiting_driver` offers (H3 disk + matching vehicle; must be online) |
| GET | `/driver/orders?scope=active\|history` | Driver | my assigned orders |
| GET | `/driver/orders/{id}` | Driver | full order + all `details` (multi-store) while `awaiting_driver` or assigned |
| POST | `/driver/orders/{id}/accept` | Driver | race-safe (`lockForUpdate` + atomic claim) → `driver_assigned` (409 if already taken) |
| POST | `/driver/orders/{id}/reject` | Driver | decline offer for this driver only; order stays `awaiting_driver` for others |
| POST | `/driver/orders/{id}/arrive` | Driver | body: `stop_type` (`pickup`\|`dropoff`), `latitude`, `longitude`, optional `detail_id`. Must be within geofence (default 500 m) or `too_far_from_stop`. Sets stop `arrived_at`; dropoff arrive starts the wait-to-cancel clock |
| POST | `/driver/orders/{id}/cancel` | Driver | after dropoff arrive + wait (default 15 min) while `picked_up`; body: `latitude`, `longitude`, optional `reason`. Return fee = ceil(max(km,1)) × per-km + app commission; `cancelled_by=driver` |
| POST | `/driver/orders/{id}/picked-up` | Driver | optional `detail_id` completes that pickup only; requires prior `/arrive` at pickup; → `picked_up` after the last one |
| POST | `/driver/orders/{id}/delivered` | Driver | multipart optional `proof_image`, optional `detail_id` completes that drop-off only; requires prior `/arrive` at dropoff; after the last one → `delivered` (snapshots admin `earnings_per_delivery` onto order) |
| GET | `/driver/earnings` | Driver | dashboard: `earnings_per_delivery` (admin), delivery earnings, tips, total |
| GET/PUT | `/admin/driver-earnings` | Admin | set `{ earnings_per_delivery }` used for each completed delivery |

Changing vehicle/docs after approval resets status to `under_review` (`can_go_online=false`).

When an order becomes `awaiting_driver` (any service: send/receive package, personal shopping, request delivery with multiple store details — cash create or Stripe webhook), **nearby approved+online drivers whose current vehicle matches the order transportation** (`car`|`motorcycle`) get `type=new_order_offer`. Filtered by H3 k-ring around every pickup (`H3_RESOLUTION` default 8, `H3_RING_K` default 2). Wrong vehicle type / far-away drivers are not notified. One accept covers the whole order (all details).

## Orders + Stripe

Flutter flow for card payments:

1. `POST /orders` → creates order `pending_payment` + Stripe PaymentIntent  
2. Response includes `payment.client_secret` — confirm with Stripe SDK  
3. Stripe calls `POST /webhooks/stripe`  
4. Flutter polls `GET /orders/{id}/payment-status` until `success=true` / `paid=true`

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| GET | `/orders` | Bearer | `?scope=active\|history&search=&page=&per_page=` + `meta` |
| POST | `/orders` | Bearer | create (+ optional `invoice_image` for personal shopping). Client sends priced `subtotal`/`total` |
| GET | `/orders/{id}` | Bearer | details + timeline + `driver` card + `receipt` |
| GET | `/orders/{id}/tracking` | Bearer | poll: status + driver + `driver_location` (only while a driver is on the order) + `stops` + `next_stop` (where the driver is heading) |
| GET | `/orders/{id}/payment-status` | Bearer | poll until Stripe webhook confirms |
| POST | `/orders/{id}/cancel` | Bearer | Body `{ cancellation_reason }` **required**. Only before driver accepts (`awaiting_driver` etc, see `can_cancel`). Paid card → Stripe refund to original method (`refund_status=refunded`) |
| PATCH | `/orders/{id}/dropoff` | Bearer | Recipient/customer moves dropoff after driver arrived at delivery; body lat/lng + optional address fields; charges extra km × per-km |
| POST | `/orders/{id}/rate` | Bearer | `{ rating: 1-5, comment? }` |

Offer search starts at **5 km** and expands **+5 km every 30s** (no cap) while `awaiting_driver` via `rush:process-awaiting-driver-offers` (scheduled every 30s). Order JSON includes fee lines (`per_km_rate`, `distance_fee`, `vehicle_fee`, `app_commission`, `location_change_*`, `return_*`, `pricing_breakdown`), `offer_search_radius_m`, `can_change_dropoff`, `can_driver_cancel`, `dropoff_wait_started_at`.

Order statuses: `pending_payment → awaiting_driver → driver_assigned → picked_up → delivered` (+ `cancelled`).
| POST | `/webhooks/stripe` | Stripe sig | marks payment paid → order confirmed |

Order body extras: `payment_method` (`card`|`cash`), `payer` (`sender`|`receiver`), `pickup_timing` (`asap`|`scheduled`), `scheduled_pickup_at`, `tip_amount`, `promo_code`, `loyalty_points_to_redeem`, `distance_km`, addresses, `package_size`, personal shopping: `shopping_request`, `is_already_paid`, `expected_order_value`, `invoice_image`.

## Filament admin panel (web UI)

URL: `/admin` (e.g. `http://127.0.0.1:8010/admin`)  
Code: `app/Filament/` (resources, widgets, pages) · Provider: `app/Providers/Filament/AdminPanelProvider.php`  
Login: users with `user_role_id = admin` and a password.  
Create admin: `php artisan rush:create-admin --email=admin@rush.local --password=password`

Includes dashboard statistics, all users / customers / stores / drivers (vehicles + verification), orders, promo codes, support tickets, payouts, wallets, payments, services, and platform settings (loyalty + driver earnings + offer timeouts).

## Promo codes (Dashboard / Admin)

Role `admin` required.

| Method | Path | Notes |
|--------|------|-------|
| GET | `/admin/promo-codes` | list |
| POST | `/admin/promo-codes` | `{ code, type: fixed|percent, value, max_redemptions?, starts_at?, expires_at? }` |

## Loyalty

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| GET | `/loyalty` | no | `aed_per_point`, `invite_reward_points`, `min_completed_orders_for_invite`, `invites_per_reward` |
| GET | `/loyalty/history` | Bearer | `summary` (balance + progress), `transactions`, `pagination`. Query: `page`, `per_page` |
| PUT | `/admin/loyalty` | Admin | update those settings |

Invite: register with `invite_code`. An invite counts once the invitee reaches `min_completed_orders_for_invite` **delivered** orders. Every `invites_per_reward` counted invites give the inviter `invite_reward_points`.

Invite link: `GET /i/{code}` (web page) offers the download and opens `rush://app/invite/{code}`. `/auth/login` with google/apple also accepts `invite_code` for new accounts.

## Notifications

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| GET | `/notifications` | Bearer | bilingual + `route` deep link + `is_read` |
| POST | `/notifications/{id}/read` | Bearer | mark one |
| POST | `/notifications/read-all` | Bearer | mark all for token user |

H3 nearby offers go only to **approved + Active (`is_online=true`)** drivers with matching vehicle.

## Support tickets

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| GET | `/support/tickets` | Bearer | `?status=` |
| POST | `/support/tickets` | Bearer | `issue_type`, `subject`, `description`, `order_id?`, optional `attachment` |
| GET | `/support/tickets/{id}` | Bearer | |
| GET | `/admin/support/tickets` | Admin | |
| PATCH | `/admin/support/tickets/{id}` | Admin | `{ status, admin_note? }` → open/in_progress/resolved/closed |

## Wallet / COD / Receipt / Push / Realtime

| Method | Path | Auth | Notes |
|--------|------|------|-------|
| GET | `/driver/wallet` | Driver | balance + transactions + payout requests |
| POST | `/driver/wallet/payouts` | Driver | `{ amount, method? }` |
| GET | `/driver/cod` | Driver | pending cash to settle with platform |
| GET/PATCH | `/admin/payouts` | Admin | list / approve-reject-paid |
| POST | `/admin/orders/{id}/settle-cod` | Admin | mark cash collected as settled |
| GET | `/orders/{id}/receipt` | Bearer | JSON receipt |
| GET | `/orders/{id}/receipt.html` | Bearer | printable HTML |
| POST | `/auth/terms/accept` | Bearer | stores `terms_accepted_at` |
| POST/DELETE | `/auth/device-tokens` | Bearer | FCM tokens (HTTP v1 via `FIREBASE_CREDENTIALS`; `FCM_FAKE=true` logs only) |

Broadcast events (needs `BROADCAST_CONNECTION` + client auth): `order.status.changed`, `driver.order.offer`, `driver.order.offer.closed`, `driver.location.updated` on private channels `users.{id}`, `drivers.{id}`, `orders.{orderId}`.

Scheduler: `rush:process-awaiting-driver-offers` every minute (renotify / expire offers).

## Env

```
STRIPE_KEY=
STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
STRIPE_CURRENCY=aed
STRIPE_FAKE=false

R2_ACCESS_KEY_ID=
R2_SECRET_ACCESS_KEY=
R2_BUCKET=
R2_ENDPOINT=https://<ACCOUNT_ID>.r2.cloudflarestorage.com
R2_PUBLIC_URL=https://cdn.example.com
R2_DEFAULT_REGION=auto
R2_USE_PATH_STYLE_ENDPOINT=true
R2_ROOT=rush
R2_FAKE=false
```

Local/tests: `STRIPE_FAKE=true` and `R2_FAKE=true` skip real providers.
