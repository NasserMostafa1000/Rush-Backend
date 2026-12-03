<?php

namespace App\Business\Services;

use App\Business\Cache\SmartCache;
use App\Data\Models\AppSetting;
use InvalidArgumentException;

/**
 * CMS legal docs (terms / privacy) for customer + driver apps.
 *
 * Stored in AppSetting as JSON per audience+doc; served via public API with SmartCache.
 */
class LegalContentService
{
    public const AUDIENCES = ['customer', 'driver'];

    public const DOCS = ['terms', 'privacy'];

    public function __construct(
        private readonly SmartCache $cache,
    ) {
    }

    public static function cacheKey(string $audience, string $doc): string
    {
        return 'rush:catalog:legal:'.$audience.':'.$doc;
    }

    public function get(string $audience, string $doc): array
    {
        $audience = $this->assertAudience($audience);
        $doc = $this->assertDoc($doc);

        return $this->cache->remember(self::cacheKey($audience, $doc), function () use ($audience, $doc) {
            $raw = AppSetting::getValue($this->settingKey($audience, $doc));
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (! is_array($decoded)) {
                $decoded = $this->defaults($audience, $doc);
            }

            return $this->normalize($audience, $doc, $decoded);
        });
    }

    /**
     * @param  array<string, mixed>  $payload  expects locales.en / locales.ar shape
     */
    public function update(string $audience, string $doc, array $payload): array
    {
        $audience = $this->assertAudience($audience);
        $doc = $this->assertDoc($doc);

        $normalized = $this->normalize($audience, $doc, $payload);
        AppSetting::setValue(
            $this->settingKey($audience, $doc),
            json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $this->cache->forget(self::cacheKey($audience, $doc));

        return $this->get($audience, $doc);
    }

    public function warmAll(): void
    {
        foreach (self::AUDIENCES as $audience) {
            foreach (self::DOCS as $doc) {
                $this->get($audience, $doc);
            }
        }
    }

    private function settingKey(string $audience, string $doc): string
    {
        return "legal.{$audience}.{$doc}";
    }

    private function assertAudience(string $audience): string
    {
        $audience = strtolower(trim($audience));
        if (! in_array($audience, self::AUDIENCES, true)) {
            throw new InvalidArgumentException('Invalid legal audience.');
        }

        return $audience;
    }

    private function assertDoc(string $doc): string
    {
        $doc = strtolower(trim($doc));
        if (! in_array($doc, self::DOCS, true)) {
            throw new InvalidArgumentException('Invalid legal document.');
        }

        return $doc;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{audience: string, doc: string, locales: array{en: array, ar: array}}
     */
    private function normalize(string $audience, string $doc, array $payload): array
    {
        $localesIn = is_array($payload['locales'] ?? null) ? $payload['locales'] : $payload;
        $defaults = $this->defaults($audience, $doc);

        return [
            'audience' => $audience,
            'doc' => $doc,
            'locales' => [
                'en' => $this->normalizeLocale($localesIn['en'] ?? [], $defaults['locales']['en']),
                'ar' => $this->normalizeLocale($localesIn['ar'] ?? [], $defaults['locales']['ar']),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $locale
     * @param  array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    private function normalizeLocale(array $locale, array $fallback): array
    {
        $sections = [];
        $rawSections = $locale['sections'] ?? $fallback['sections'];
        if (is_array($rawSections)) {
            foreach ($rawSections as $section) {
                if (! is_array($section)) {
                    continue;
                }
                $title = trim((string) ($section['title'] ?? ''));
                $body = trim((string) ($section['body'] ?? ''));
                if ($title === '' && $body === '') {
                    continue;
                }
                $sections[] = [
                    'title' => $title,
                    'body' => $body,
                ];
            }
        }
        if ($sections === []) {
            $sections = $fallback['sections'];
        }

        return [
            'title' => trim((string) ($locale['title'] ?? $fallback['title'])),
            'notice_label' => trim((string) ($locale['notice_label'] ?? $fallback['notice_label'])),
            'notice' => trim((string) ($locale['notice'] ?? $fallback['notice'])),
            'sections' => $sections,
            'footer_title' => trim((string) ($locale['footer_title'] ?? $fallback['footer_title'])),
            'footer_tagline' => trim((string) ($locale['footer_tagline'] ?? $fallback['footer_tagline'])),
        ];
    }

    /**
     * @return array{audience: string, doc: string, locales: array{en: array, ar: array}}
     */
    private function defaults(string $audience, string $doc): array
    {
        if ($doc === 'privacy') {
            return $this->defaultPrivacy($audience);
        }

        return $audience === 'driver'
            ? $this->defaultDriverTerms()
            : $this->defaultCustomerTerms();
    }

    private function defaultDriverTerms(): array
    {
        return [
            'audience' => 'driver',
            'doc' => 'terms',
            'locales' => [
                'en' => [
                    'title' => 'Terms of Service & Disclaimer',
                    'notice_label' => 'Important Notice',
                    'notice' => 'By using RUSH delivery services, you acknowledge and agree to the following terms and conditions.',
                    'sections' => [
                        [
                            'title' => '1. Driver Responsibilities',
                            'body' => 'Drivers are responsible for completing assigned deliveries safely, professionally, and within the agreed timeframe.',
                        ],
                        [
                            'title' => '2. Package Handling',
                            'body' => 'Drivers must handle packages with care. Any loss or damage caused by the driver may result in investigation and possible liability.',
                        ],
                        [
                            'title' => '3. Prohibited Items',
                            'body' => 'Drivers must not transport illegal, dangerous, or restricted items. Suspicious packages must be reported immediately.',
                        ],
                        [
                            'title' => '4. Delivery Confirmation',
                            'body' => 'Drivers must ensure correct delivery confirmation through the app. False confirmations or fraudulent activity are strictly prohibited.',
                        ],
                        [
                            'title' => '5. Payments & Wallet',
                            'body' => 'Earnings, bonuses, and deductions are reflected in the driver’s wallet. Drivers must provide accurate payout details (bank information or Zain Cash payment link).',
                        ],
                        [
                            'title' => '6. Account & Information Accuracy',
                            'body' => 'Drivers must provide accurate personal and vehicle information. Account sharing is strictly prohibited.',
                        ],
                        [
                            'title' => '7. Liability & Legal Compliance',
                            'body' => 'Drivers are responsible for complying with traffic laws and local regulations. RUSH acts as an intermediary platform and is not responsible for driver misconduct or traffic violations.',
                        ],
                        [
                            'title' => '8. Acceptance of Terms',
                            'body' => 'By registering or accepting a delivery request, the driver confirms that they have read, understood, and agreed to these terms.',
                        ],
                    ],
                    'footer_title' => 'RUSH Delivery Services',
                    'footer_tagline' => 'Delivering with care, moving with trust.',
                ],
                'ar' => [
                    'title' => 'الشروط والأحكام وإخلاء المسؤولية',
                    'notice_label' => 'تنويه هام',
                    'notice' => 'باستخدام خدمات توصيل RUSH، فإنك تقر وتوافق على الشروط والأحكام التالية.',
                    'sections' => [
                        [
                            'title' => '1. مسؤوليات السائق',
                            'body' => 'يلتزم السائق بإتمام التوصيلات المسندة بأمان واحترافية وضمن الوقت المتفق عليه.',
                        ],
                        [
                            'title' => '2. التعامل مع الطرود',
                            'body' => 'يجب التعامل مع الطرود بعناية. أي فقدان أو تلف ناتج عن السائق قد يؤدي إلى تحقيق ومسؤولية محتملة.',
                        ],
                        [
                            'title' => '3. المواد المحظورة',
                            'body' => 'يُمنع نقل مواد غير قانونية أو خطرة أو محظورة، ويجب الإبلاغ فورًا عن أي طرد مشبوه.',
                        ],
                        [
                            'title' => '4. تأكيد التسليم',
                            'body' => 'يجب تأكيد التسليم بشكل صحيح عبر التطبيق. التأكيدات الكاذبة أو أي نشاط احتيالي محظور تمامًا.',
                        ],
                        [
                            'title' => '5. المدفوعات والمحفظة',
                            'body' => 'تظهر الأرباح والمكافآت والخصومات في محفظة السائق. يجب تقديم بيانات سحب صحيحة (حساب بنكي أو رابط زين كاش).',
                        ],
                        [
                            'title' => '6. الحساب ودقة المعلومات',
                            'body' => 'يجب تقديم معلومات شخصية ومركبة دقيقة. مشاركة الحساب محظورة تمامًا.',
                        ],
                        [
                            'title' => '7. المسؤولية والامتثال القانوني',
                            'body' => 'يلتزم السائق بقوانين المرور واللوائح المحلية. تعمل RUSH كمنصة وسيطة وليست مسؤولة عن سوء سلوك السائق أو مخالفات المرور.',
                        ],
                        [
                            'title' => '8. قبول الشروط',
                            'body' => 'بالتسجيل أو قبول طلب توصيل، يؤكد السائق أنه قرأ هذه الشروط وفهمها ووافق عليها.',
                        ],
                    ],
                    'footer_title' => 'خدمات توصيل RUSH',
                    'footer_tagline' => 'نوصل بعناية، ونتحرك بثقة.',
                ],
            ],
        ];
    }

    private function defaultCustomerTerms(): array
    {
        return [
            'audience' => 'customer',
            'doc' => 'terms',
            'locales' => [
                'en' => [
                    'title' => 'Terms of Service & Disclaimer',
                    'notice_label' => 'Important Notice',
                    'notice' => 'By using RUSH delivery services, you acknowledge and agree to the following terms and conditions.',
                    'sections' => [
                        [
                            'title' => '1. Service Use',
                            'body' => 'RUSH connects customers with drivers to deliver packages. You agree to provide accurate pickup, drop-off, and package details.',
                        ],
                        [
                            'title' => '2. Payments',
                            'body' => 'Fees, tips, promos, and loyalty redemptions are shown before you confirm. Card and cash rules follow the in-app checkout.',
                        ],
                        [
                            'title' => '3. Prohibited Items',
                            'body' => 'Illegal, dangerous, or restricted items cannot be delivered. Suspicious requests may be cancelled.',
                        ],
                        [
                            'title' => '4. Liability',
                            'body' => 'RUSH acts as an intermediary platform. Package contents and recipient availability remain the customer’s responsibility unless otherwise required by law.',
                        ],
                        [
                            'title' => '5. Acceptance',
                            'body' => 'Creating an account or placing an order confirms that you have read and agreed to these terms.',
                        ],
                    ],
                    'footer_title' => 'RUSH Delivery Services',
                    'footer_tagline' => 'Delivering with care, moving with trust.',
                ],
                'ar' => [
                    'title' => 'الشروط والأحكام وإخلاء المسؤولية',
                    'notice_label' => 'تنويه هام',
                    'notice' => 'باستخدام خدمات توصيل RUSH، فإنك تقر وتوافق على الشروط والأحكام التالية.',
                    'sections' => [
                        [
                            'title' => '1. استخدام الخدمة',
                            'body' => 'تربط RUSH العملاء بالسائقين لتوصيل الطرود. توافق على تقديم بيانات الاستلام والتسليم والطرود بدقة.',
                        ],
                        [
                            'title' => '2. المدفوعات',
                            'body' => 'تظهر الرسوم والإكراميات والعروض واستبدال نقاط الولاء قبل التأكيد وفق قواعد الدفع داخل التطبيق.',
                        ],
                        [
                            'title' => '3. المواد المحظورة',
                            'body' => 'لا يمكن توصيل مواد غير قانونية أو خطرة أو محظورة، وقد يُلغى أي طلب مشبوه.',
                        ],
                        [
                            'title' => '4. المسؤولية',
                            'body' => 'تعمل RUSH كمنصة وسيطة. يبقى محتوى الطرد وتوفر المستلم مسؤولية العميل ما لم يقتضِ القانون خلاف ذلك.',
                        ],
                        [
                            'title' => '5. القبول',
                            'body' => 'إنشاء حساب أو تقديم طلب يؤكد أنك قرأت هذه الشروط ووافقت عليها.',
                        ],
                    ],
                    'footer_title' => 'خدمات توصيل RUSH',
                    'footer_tagline' => 'نوصل بعناية، ونتحرك بثقة.',
                ],
            ],
        ];
    }

    private function defaultPrivacy(string $audience): array
    {
        return [
            'audience' => $audience,
            'doc' => 'privacy',
            'locales' => [
                'en' => [
                    'title' => 'Privacy Policy',
                    'notice_label' => 'Your privacy',
                    'notice' => 'RUSH collects and uses account, location, and order data to operate delivery services securely.',
                    'sections' => [
                        [
                            'title' => '1. Data we collect',
                            'body' => 'We collect profile details, phone number, delivery addresses, device tokens, and location while using the app.',
                        ],
                        [
                            'title' => '2. How we use data',
                            'body' => 'Data is used to match orders, support payments, send notifications, improve safety, and provide customer support.',
                        ],
                        [
                            'title' => '3. Sharing',
                            'body' => 'We share necessary trip details with the other party on an order and with processors required to complete payments.',
                        ],
                        [
                            'title' => '4. Security',
                            'body' => 'We apply access controls and encryption in transit. You should keep your device and account credentials secure.',
                        ],
                    ],
                    'footer_title' => 'RUSH Delivery Services',
                    'footer_tagline' => 'Delivering with care, moving with trust.',
                ],
                'ar' => [
                    'title' => 'سياسة الخصوصية',
                    'notice_label' => 'خصوصيتك',
                    'notice' => 'تجمع RUSH بيانات الحساب والموقع والطلبات وتشغّلها لتشغيل خدمات التوصيل بأمان.',
                    'sections' => [
                        [
                            'title' => '1. البيانات التي نجمعها',
                            'body' => 'نجمع بيانات الملف الشخصي ورقم الهاتف وعناوين التوصيل ورموز الجهاز والموقع أثناء استخدام التطبيق.',
                        ],
                        [
                            'title' => '2. كيفية استخدام البيانات',
                            'body' => 'تُستخدم البيانات لمطابقة الطلبات والدفع والإشعارات وتحسين الأمان ودعم العملاء.',
                        ],
                        [
                            'title' => '3. المشاركة',
                            'body' => 'نشارك تفاصيل الرحلة الضرورية مع الطرف الآخر في الطلب ومع مزودي الدفع عند الحاجة.',
                        ],
                        [
                            'title' => '4. الأمان',
                            'body' => 'نطبّق ضوابط وصول وتشفيرًا أثناء النقل. يرجى الحفاظ على أمان جهازك وبيانات الدخول.',
                        ],
                    ],
                    'footer_title' => 'خدمات توصيل RUSH',
                    'footer_tagline' => 'نوصل بعناية، ونتحرك بثقة.',
                ],
            ],
        ];
    }
}
