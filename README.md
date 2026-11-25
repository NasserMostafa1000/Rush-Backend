# Rush Backend

باكند منصة **Rush** للتوصيل المعتمد على الموقع — يخدم تطبيقات Flutter (عميل شخصي / متجر / سائق) ولوحة إدارة Filament.

| | |
|---|---|
| **Base URL** | `http://127.0.0.1:8010/api/v1` |
| **Swagger** | `http://127.0.0.1:8010/docs` |
| **OpenAPI** | `http://127.0.0.1:8010/docs/openapi.yaml` |
| **Admin** | `http://127.0.0.1:8010/admin` |
| **Auth** | `Authorization: Bearer {token}` عبر Laravel Sanctum |

---

## ١) شرح المشروع

Rush منصة توصيل متعددة الأدوار:

- **Personal** — عميل يرسل/يستلم طرد أو يطلب تسوق شخصي أو توصيل متعدد المتاجر
- **Store** — حساب متجر (يتطلب صورة رخصة عند التسجيل)
- **Driver** — كابتن يكمل onboarding ثم يستقبل عروض الطلبات القريبة
- **Admin** — تشغيل المنصة من Filament + Admin API

### دورة حياة الطلب

```
pending_payment → awaiting_driver → driver_assigned → picked_up → delivered
                      ↘ cancelled
```

- **بطاقة (card):** يُنشأ الطلب `pending_payment` + Stripe PaymentIntent → Flutter يؤكد الدفع → Webhook يحوّل الطلب إلى `awaiting_driver`
- **كاش (cash):** يبدأ مباشرة `awaiting_driver`
- مطابقة السائقين القريبين عبر **H3** حسب موقع الاستلام ونوع المركبة (`car` / `motorcycle`)

### الوحدات الرئيسية

| الوحدة | الوظيفة |
|---|---|
| Auth / Profile | تسجيل ودخول، توكن، لغة، موقع + H3، صور، FCM |
| Catalog | خدمات وأسعار، تفضيلات التسليم، سرعات، مركبات |
| Orders | إنشاء/تتبع/إلغاء/تقييم + إيصال |
| Payments | Stripe + كاش + استرجاع عند الإلغاء |
| Drivers | توثيق، مركبة، أونلاين، قبول/رفض، محفظة، COD |
| Loyalty / Promo | نقاط دعوة وكوبونات |
| Notifications | إشعارات داخل التطبيق + Push |
| Support | تذاكر دعم |
| Admin | تشغيل مالي وتشغيلي وكتالوج |

> **مهم للتسعير:** Flutter يحسب `subtotal` / `total` من أسعار الكتالوج. الباكند **لا يعيد تسعير** الطلب؛ يطبّق فقط الخصم (برومو + ولاء) والبقشيش على المبالغ المرسلة.

---

## ٢) التفاصيل التقنية (Tech Stack)

| التقنية | الاستخدام |
|---|---|
| **PHP 8.2+ / Laravel 11** | إطار الـ API |
| **Laravel Sanctum** | توكنات API |
| **Filament 3** | لوحة إدارة ويب (عربي / إنجليزي) |
| **PostgreSQL** | قاعدة البيانات الأساسية (مع دعم SQLite محليًا) |
| **Stripe** | دفع البطاقة + Webhook + Refund |
| **Cloudflare R2** | تخزين الصور (رخص، مستندات، إثبات تسليم) |
| **H3 (`ligorikus/h3-php`)** | مطابقة السائقين القريبين (resolution / ring) |
| **FCM** | إشعارات Push (مع `FCM_FAKE` محليًا) |
| **OpenAPI 3 + Swagger UI** | توثيق تفاعلي |
| **PHPUnit** | Feature / Unit tests |

### متغيرات بيئة مهمة

```env
STRIPE_KEY=
STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
STRIPE_CURRENCY=aed
STRIPE_FAKE=false

R2_ACCESS_KEY_ID=
R2_SECRET_ACCESS_KEY=
R2_BUCKET=
R2_ENDPOINT=
R2_PUBLIC_URL=
R2_FAKE=false

H3_RESOLUTION=8
H3_RING_K=2
FCM_FAKE=true
```

محليًا/للاختبار: `STRIPE_FAKE=true` و `R2_FAKE=true` يتجاوزان المزودين الحقيقيين.

---

## ٣) ما يميّز الـ Clean Code في المشروع

المشروع مبني على **طبقات واضحة (3-Tier)** تفصل HTTP عن منطق العمل عن البيانات:

```
Presentation  →  Business  →  Data
 Controllers      Services      Eloquent Models
                  Auth / DTOs
                  Exceptions
```

### هيكل المجلدات

| الطبقة | المسار | المسؤولية |
|---|---|---|
| **Presentation** | `app/Presentation/Http/Controllers/Api/...` | تحقق المدخلات، استدعاء الخدمات، إرجاع JSON فقط |
| **Business** | `app/Business/Services/*` | قواعد العمل، التسعير الجزئي، الدفع، H3، العرض `present()` |
| **Business Auth** | `app/Business/Auth/...` | Factory + Providers + DTO |
| **Data** | `app/Data/Models/*` | نماذج Eloquent فقط |

### أنماط Clean Code المستخدمة فعليًا

1. **Separation of Concerns**  
   الكنترولر رفيع؛ المنطق داخل Services (`OrderService`, `AuthService`, `DriverOrderService`…).

2. **Factory + Strategy للمصادقة**  
   - `AuthProviderFactory` يختار المزود  
   - `AuthProviderInterface`  
   - `GoogleAuthProvider` / `AppleAuthProvider` / `PhoneAuthProvider`  
   - `AuthRequest` كـ DTO موحّد للتسجيل/الدخول

3. **Exceptions موحّدة للـ API**  
   `ApiException` + `ApiError` ترجع شكل ثابت:
   ```json
   { "message": "...", "code": "license_required", "errors": null }
   ```

4. **Presenters داخل الخدمات**  
   بدل API Resources متناثرة: `OrderService::present()` و `presentPayment()` توحّد شكل الاستجابة للتطبيق.

5. **IDs عامة آمنة**  
   - الطلبات: `RSH-XXXXXX` عبر `RushId`  
   - المستخدمون والمدفوعات: `public_id` (ULID) — لا يُعرَّض الـ auto-increment

6. **Middleware للأدوار**  
   `auth:sanctum` + `EnsureDriver` / `EnsureAdmin` بدل تشتيت فحوصات الصلاحية.

7. **Race-safe لقبول الطلب**  
   قبول السائق يستخدم قفلًا ذريًا (`lockForUpdate`) لتفادي تعيين سائقين لنفس الطلب.

8. **أحداث بث واضحة**  
   `OrderStatusChanged`, `DriverOrderOfferCreated`, `DriverLocationUpdated` على قنوات خاصة.

9. **قابلية الاختبار**  
   Feature tests تغطي Auth / Orders / Drivers / Catalog وتثبت أشكال JSON الحقيقية.

---

## ٤) التشغيل السريع

```bash
composer install
cp .env.example .env
php artisan key:generate
# اضبط قاعدة البيانات في .env
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8010
```

إنشاء أدمن:

```bash
php artisan rush:create-admin --email=admin@rush.local --password=password
```

الاختبارات:

```bash
php artisan test
```

---

## ٥) المصادقة (Auth)

### التسجيل — `POST /auth/register`

**Body (JSON أو multipart لو فيه صورة):**

```json
{
  "login_provider_name": "phone",
  "phone": "+9715xxxxxxx",
  "token": null,
  "user_type": "personal",
  "preferred_language": "en",
  "name": "Ali",
  "invite_code": "ABC123",
  "latitude": 25.2048,
  "longitude": 55.2708
}
```

| الحقل | القيم / الملاحظات |
|---|---|
| `login_provider_name` | `google` \| `apple` \| `phone` |
| `user_type` | `personal` \| `store` \| `driver` |
| `token` | مطلوب لمزودي السوشيال |
| `license_image` | **مطلوب للمتجر** (رفع إلى R2) |
| `preferred_language` | `en` \| `ar` |

**Response `201`:**

```json
{
  "token": "1|xxxxxxxxxxxxxxxx",
  "user": {
    "id": "01H...",
    "name": "Ali",
    "email": null,
    "phone": "+9715xxxxxxx",
    "user_type": "personal",
    "preferred_language": "en",
    "auth_provider": "phone",
    "invite_code": "ALI001",
    "loyalty_points": 0,
    "loyalty": {
      "aed_per_point": "0.10",
      "balance": 0
    },
    "location": {
      "latitude": 25.2048,
      "longitude": 55.2708,
      "h3_index": "8843a1..."
    },
    "driver": null,
    "profile_image_url": null,
    "license_image_url": null,
    "push_notifications_enabled": true,
    "terms_accepted_at": null
  }
}
```

### الدخول — `POST /auth/login`

نفس حقول المزود تقريبًا. يرجع `{ token, user }` كاملًا (بما فيه `driver` و `location` إن وُجدا).

### مسارات Auth الأخرى (Bearer)

| Method | Path | Body / ملاحظات |
|---|---|---|
| GET | `/auth/me` | البروفايل الكامل |
| POST | `/auth/logout` | يحذف توكن الجلسة الحالية فقط |
| PATCH | `/auth/language` | `{ "preferred_language": "ar" }` |
| PATCH/POST | `/auth/profile` | اسم/إيميل/هاتف/لغة/إشعارات + `profile_image` في POST |
| PATCH | `/auth/location` | `{ "latitude", "longitude" }` → GPS + H3 |
| POST | `/auth/device-tokens` | `{ "token", "platform?", "device_name?" }` |
| DELETE | `/auth/device-tokens` | `{ "token" }` |
| POST | `/auth/terms/accept` | يخزّن `terms_accepted_at` |

---

## ٦) الكتالوج (عام — بدون توكن)

Flutter يبني التسعير من هذه النقاط:

| Method | Path | Response key |
|---|---|---|
| GET | `/services` | `services[]` → `id`, `code`, `name`, `standard_price`, `rushing_time_price`, `currency` |
| GET | `/delivery-preferences` | تفضيلات التسليم (Call on arrival / Don’t knock …) |
| GET | `/delivery-speeds` | `standard` \| `rush` |
| GET | `/transportations` | `car` \| `motorcycle` + `surcharge_price` |
| GET | `/loyalty` | `aed_per_point`, `invite_reward_points`, `min_completed_orders_for_invite` |

**مثال `GET /services`:**

```json
{
  "services": [
    {
      "id": 1,
      "code": "send_package",
      "name": "Send a package",
      "standard_price": "15.00",
      "rushing_time_price": "25.00",
      "currency": "AED"
    }
  ]
}
```

---

## ٧) الطلبات (Orders) — Bearer

### إنشاء طلب — `POST /orders`

**Body مبسّط (إرسال طرد ببطاقة):**

```json
{
  "service": "send a package",
  "subtotal": "30.50",
  "total": "30.50",
  "tip_amount": "0",
  "distance_km": "3.2",
  "payment_method": "card",
  "payer": "sender",
  "pickup_timing": "asap",
  "promo_code": null,
  "loyalty_points_to_redeem": 0,
  "details": [
    {
      "transportation": "motorcycle",
      "delivery_speed": "standard",
      "delivery_preference": "call_on_arrival",
      "pickup_latitude": "25.20",
      "pickup_longitude": "55.27",
      "dropoff_latitude": "25.21",
      "dropoff_longitude": "55.28",
      "pickup_address": "Business Bay",
      "pickup_building_name": "Bay Square",
      "pickup_apartment_number": "1204",
      "dropoff_address": "Downtown",
      "dropoff_building_name": "Burj Residence",
      "dropoff_apartment_number": "5B",
      "package_size": "medium",
      "sender_name": "Ali",
      "sender_phone": "+9715xxxxxxx",
      "receiver_name": "Sara",
      "receiver_phone": "+9715yyyyyyy",
      "inside_the_package": "Documents",
      "pickup_notes": "Reception",
      "dropoff_notes": "Leave at door"
    }
  ]
}
```

**حقول مهمة على مستوى الطلب**

| الحقل | القيم |
|---|---|
| `service` | id رقمي أو اسم الخدمة |
| `payment_method` | `card` \| `cash` |
| `payer` | `sender` \| `receiver` |
| `pickup_timing` | `asap` \| `scheduled` |
| `scheduled_pickup_at` | مطلوب لو scheduled |
| `details[]` | محطات الاستلام/التسليم (متعدد للمتاجر) |

**Response `201` — بطاقة:**

```json
{
  "order": {
    "id": "RSH-A1B2C3",
    "service_id": 1,
    "status": "pending_payment",
    "subtotal": "30.50",
    "discount_amount": "0.00",
    "tip_amount": "0.00",
    "total": "30.50",
    "can_cancel": true,
    "details": [ /* ... */ ],
    "timeline": [],
    "driver": null,
    "receipt": { "order_id": "RSH-A1B2C3", "currency": "AED", "total": "30.50" }
  },
  "payment": {
    "id": "01H...",
    "order_id": "RSH-A1B2C3",
    "method": "card",
    "status": "requires_action",
    "amount": "30.50",
    "currency": "aed",
    "client_secret": "pi_xxx_secret_yyy",
    "transaction_id": null,
    "paid_at": null
  }
}
```

**Response — كاش:** `order.status = awaiting_driver` و `payment.method = cash` بدون `client_secret`.

### تدفق دفع البطاقة

1. `POST /orders` → احفظ `payment.client_secret`
2. أكّد الدفع من Stripe SDK في التطبيق
3. Stripe يستدعي `POST /webhooks/stripe`
4. التطبيق يعمل poll على `GET /orders/{id}/payment-status` حتى:

```json
{
  "order_id": "RSH-A1B2C3",
  "order_status": "awaiting_driver",
  "paid": true,
  "success": true,
  "payment": { "status": "paid", "method": "card" }
}
```

### باقي مسارات الطلب

| Method | Path | Body / Response |
|---|---|---|
| GET | `/orders` | Query: `scope=active\|history`, `search`, `page`, `per_page` → `{ orders, meta }` |
| GET | `/orders/{id}` | تفاصيل + timeline + driver + receipt |
| GET | `/orders/{id}/tracking` | حالة + موقع السائق للتتبع اللحظي |
| GET | `/orders/{id}/receipt` | إيصال JSON |
| GET | `/orders/{id}/receipt.html` | إيصال HTML للطباعة |
| POST | `/orders/{id}/cancel` | `{ "cancellation_reason": "..." }` — قبل قبول السائق؛ بطاقة مدفوعة → Refund |
| POST | `/orders/{id}/rate` | `{ "rating": 1-5, "comment": "..." }` |

**شكل عنصر الطلب في `present()` يشمل أيضًا:** `driver`, `timeline[]`, `details[]` (مباني/شقق، تسوق، ملاحظات)، `refund_status`, `can_cancel`.

---

## ٨) العناوين المحفوظة — Bearer

| Method | Path |
|---|---|
| GET/POST | `/addresses` |
| PATCH/DELETE | `/addresses/{id}` |

**Body إنشاء/تحديث:**

```json
{
  "label": "home",
  "address": "Business Bay, Dubai",
  "latitude": 25.20,
  "longitude": 55.27,
  "notes": "Near metro"
}
```

`label`: `home` \| `work` \| `other`

---

## ٩) السائق (Driver) — Bearer + دور Driver

### Onboarding

| Method | Path | Body |
|---|---|---|
| GET | `/driver/profile` | حالة التوثيق + نواقص `missing_requirements` |
| PATCH | `/driver/profile` | هوية، طوارئ، بنك/Ziina، منطقة خدمة، اسم |
| POST | `/driver/documents` | multipart: `national_id_front/back`, `personal_photo`, `driving_license_front` |
| PUT/POST | `/driver/vehicle` | `transportation`: `car`\|`motorcycle` + موديل/لوحة/لون/صور |
| POST | `/driver/submit` | يحوّل الحالة إلى `under_review` |

### التشغيل اليومي

| Method | Path | Body / ملاحظات |
|---|---|---|
| PATCH | `/driver/online` | `{ "is_online": true, "latitude": 25.2, "longitude": 55.27 }` |
| GET | `/driver/orders/available` | عروض H3 القريبة المطابقة للمركبة |
| GET | `/driver/orders` | `?scope=active\|history` |
| GET | `/driver/orders/{id}` | تفاصيل الطلب (يشمل كل `details`) |
| POST | `/driver/orders/{id}/accept` | قبول ذري → `driver_assigned` (409 لو اتأخد) |
| POST | `/driver/orders/{id}/reject` | رفض لهذا السائق فقط |
| POST | `/driver/orders/{id}/picked-up` | → `picked_up` |
| POST | `/driver/orders/{id}/delivered` | multipart اختياري `proof_image` |
| GET | `/driver/earnings` | أرباح التوصيل + البقشيش |
| GET | `/driver/wallet` | رصيد + حركات + طلبات سحب |
| POST | `/driver/wallet/payouts` | `{ "amount": 50, "method": "iban" }` |
| GET | `/driver/cod` | كاش معلّق للتسوية مع المنصة |

تعديل المركبة/المستندات بعد الاعتماد يعيد الحالة إلى `under_review` ويوقف الأونلاين.

---

## ١٠) الإشعارات والدعم — Bearer

### Notifications

| Method | Path |
|---|---|
| GET | `/notifications` |
| POST | `/notifications/{id}/read` |
| POST | `/notifications/read-all` |

الاستجابة ثنائية اللغة + `route` للـ deep link + `is_read`.

### Support

**`POST /support/tickets`**

```json
{
  "issue_type": "order",
  "subject": "Late delivery",
  "description": "Driver is 40 minutes late",
  "order_id": "RSH-A1B2C3"
}
```

اختياري: `attachment` (ملف).  
الحالات: `open` → `in_progress` → `resolved` / `closed`.

---

## ١١) Admin API — Bearer + دور Admin

| Method | Path | Body / ملاحظات |
|---|---|---|
| GET/POST | `/admin/promo-codes` | `{ code, type: fixed\|percent, value, max_redemptions?, starts_at?, expires_at? }` |
| PUT | `/admin/loyalty` | إعدادات نقاط الولاء |
| POST | `/admin/drivers/{public_id}/verify` | `{ status: approved\|rejected\|under_review, note? }` |
| GET/PUT | `/admin/driver-earnings` | `{ earnings_per_delivery }` |
| PATCH | `/admin/services/{id}` | تحديث أسعار/اسم الخدمة |
| PATCH | `/admin/transportations/{id}` | `surcharge_price` / label |
| GET | `/admin/support/tickets` | كل التذاكر |
| PATCH | `/admin/support/tickets/{id}` | `{ status, admin_note? }` |
| GET | `/admin/payouts` | طلبات السحب |
| PATCH | `/admin/payouts/{id}` | اعتماد / رفض / مدفوع |
| POST | `/admin/orders/{id}/settle-cod` | تسوية كاش السائق |

### لوحة Filament (`/admin`)

تدير: العملاء، المتاجر، السائقين، الطلبات، المدفوعات، المحافظ، البرومو، الدعم، الخدمات، إعدادات المنصة (ولاء + أرباح السائق + مهلة العروض).

---

## ١٢) أخطاء API الموحّدة

عند فشل منطق العمل يرجع الباكند عادةً:

```json
{
  "message": "license_image is required for store/company registration.",
  "code": "license_required"
}
```

مع HTTP status مناسب (`422`, `403`, `404`, `409`…).  
مثال شائع عند قبول طلب مأخوذ: **409**.

---

## ١٣) Realtime & Scheduler

**أحداث البث (عند تفعيل Broadcasting):**

| Event | Channel |
|---|---|
| `order.status.changed` | `users.{id}` / `orders.{orderId}` |
| `driver.order.offer` | `drivers.{id}` |
| `driver.location.updated` | `orders.{orderId}` |

**Scheduler:** الأمر `rush:process-awaiting-driver-offers` كل دقيقة — إعادة تنبيه / انتهاء عروض السائقين.

---

## ١٤) خريطة التوثيق داخل الريبو

| الملف | المحتوى |
|---|---|
| `info/API.md` | ملاحظات API تفصيلية للفريق |
| `info/FILAMENT_ADMIN.md` | دليل لوحة الأدمن |
| `docs/openapi.yaml` | مواصفة OpenAPI رسمية |
| `tests/Feature/*` | أمثلة JSON حقيقية معتمدة بالاختبارات |

---

## ١٥) المستودع

Private: [Project-Rush-app/rush-backend](https://github.com/Project-Rush-app/rush-backend)
