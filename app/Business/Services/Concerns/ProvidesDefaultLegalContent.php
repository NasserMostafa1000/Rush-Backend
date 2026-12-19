<?php

namespace App\Business\Services\Concerns;


/**
 * Built-in terms and privacy texts.
 */
trait ProvidesDefaultLegalContent
{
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
                            'body' => 'تظهر الأرباح والمكافآت والخصومات في محفظة السائق. يجب تقديم بيانات سحب صحيحة (حساب بنكي أو رابط دفع Ziina).',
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
                            'title' => '1. Responsibility for Shipments',
                            'body' => 'RUSH acts as an intermediary between customers and delivery drivers. We are not responsible for the contents of packages sent through our platform.',
                        ],
                        [
                            'title' => '2. Prohibited Items',
                            'body' => 'Users are prohibited from sending illegal, dangerous, hazardous, prohibited, or restricted items through the service.',
                        ],
                        [
                            'title' => '3. Package Contents',
                            'body' => 'The sender is solely responsible for ensuring that the package contents are lawful, properly packed, and accurately declared.',
                        ],
                        [
                            'title' => '4. Loss or Damage',
                            'body' => 'RUSH shall not be held liable for loss, damage, theft, leakage, or any consequences arising from the contents of a shipment, improper packaging, or inaccurate information provided by the sender.',
                        ],
                        [
                            'title' => '5. Legal Compliance',
                            'body' => 'The sender assumes full responsibility for any legal consequences, claims, penalties, or disputes related to the package contents.',
                        ],
                        [
                            'title' => '6. Acceptance of Terms',
                            'body' => 'By proceeding with your shipment, you confirm that you have read, understood, and agreed to this disclaimer.',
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
                            'title' => '1. المسؤولية عن الشحنات',
                            'body' => 'تعمل RUSH كوسيط بين العملاء وسائقي التوصيل، ولسنا مسؤولين عن محتويات الطرود المرسلة عبر منصتنا.',
                        ],
                        [
                            'title' => '2. المواد المحظورة',
                            'body' => 'يُمنع على المستخدمين إرسال أي مواد غير قانونية أو خطرة أو محظورة أو مقيدة عبر الخدمة.',
                        ],
                        [
                            'title' => '3. محتويات الطرد',
                            'body' => 'المرسل هو المسؤول الوحيد عن التأكد من أن محتويات الطرد قانونية ومغلفة بشكل سليم ومصرّح عنها بدقة.',
                        ],
                        [
                            'title' => '4. الفقدان أو التلف',
                            'body' => 'لا تتحمل RUSH أي مسؤولية عن الفقدان أو التلف أو السرقة أو التسرب أو أي عواقب ناتجة عن محتويات الشحنة أو سوء التغليف أو المعلومات غير الدقيقة المقدمة من المرسل.',
                        ],
                        [
                            'title' => '5. الالتزام القانوني',
                            'body' => 'يتحمل المرسل المسؤولية الكاملة عن أي عواقب قانونية أو مطالبات أو غرامات أو نزاعات تتعلق بمحتويات الطرد.',
                        ],
                        [
                            'title' => '6. قبول الشروط',
                            'body' => 'بمتابعتك لإرسال الشحنة، فإنك تؤكد أنك قرأت هذا الإخلاء وفهمته ووافقت عليه.',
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
