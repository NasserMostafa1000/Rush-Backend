<?php

namespace App\Filament\Pages;

use App\Business\Services\DriverEarningsSettingsService;
use App\Business\Services\LoyaltyService;
use App\Data\Models\AppSetting;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class PlatformSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 90;

    public static function getNavigationLabel(): string
    {
        return __('admin.nav.platform_settings');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.catalog');
    }

    public function getTitle(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.nav.platform_settings');
    }

    protected static string $view = 'filament.pages.platform-settings';

    public ?array $data = [];

    public function mount(): void
    {
        $loyalty = app(LoyaltyService::class)->info();
        $earnings = app(DriverEarningsSettingsService::class)->current();

        $this->form->fill([
            'aed_per_point' => $loyalty['aed_per_point'],
            'invite_reward_points' => $loyalty['invite_reward_points'],
            'min_completed_orders_for_invite' => $loyalty['min_completed_orders_for_invite'],
            'invites_per_reward' => $loyalty['invites_per_reward'],
            'app_download_url' => AppSetting::getValue('app.download_url'),
            'earnings_per_delivery' => $earnings['earnings_per_delivery'],
            'offer_timeout_minutes' => AppSetting::intValue('order.offer_timeout_minutes', 15),
            'offer_renotify_minutes' => AppSetting::intValue('order.offer_renotify_minutes', 5),
            'low_rating_threshold' => \App\Business\Support\DriverRatingPriority::threshold(),
            'low_rating_delay_minutes' => \App\Business\Support\DriverRatingPriority::delayMinutes(),
            'offer_expand_step_meters' => AppSetting::intValue('order.offer_expand_step_meters', 5000),
            'max_offer_radius_meters' => AppSetting::intValue('order.max_offer_radius_meters', 20000),
            'offer_expand_interval_seconds' => AppSetting::intValue('order.offer_expand_interval_seconds', 30),
            'arrival_geofence_meters' => AppSetting::intValue('order.arrival_geofence_meters', 500),
            'dropoff_wait_minutes' => AppSetting::intValue('order.dropoff_wait_minutes', 15),
            'app_commission_aed' => AppSetting::getValue('order.app_commission_aed') ?? '5',
            'min_order_fee' => AppSetting::getValue('order.min_order_fee') ?? '0',
            'rush_fee_aed' => AppSetting::getValue('order.rush_fee_aed') ?? '0',
            'return_per_km_car' => AppSetting::getValue('order.return_per_km_car'),
            'return_per_km_motorcycle' => AppSetting::getValue('order.return_per_km_motorcycle'),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make(__('admin.sections.loyalty'))
                    ->schema([
                        Forms\Components\TextInput::make('aed_per_point')
                            ->label(__('admin.fields.aed_per_point'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.aed_per_point'))
                            ->rushHelp(
                                'How many AED one loyalty point is worth when redeeming.',
                                'كم درهم تساوي نقطة الولاء الواحدة عند الاستبدال.'
                            ),
                        Forms\Components\TextInput::make('invite_reward_points')
                            ->label(__('admin.fields.invite_reward_points'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.invite_reward_points'))
                            ->rushHelp(
                                'Points granted to the inviter for each group of successful invites. 0 turns this reward off.',
                                'النقاط التي يحصل عليها الداعي عن كل مجموعة دعوات ناجحة. 0 يوقف هذه المكافأة.'
                            ),
                        Forms\Components\TextInput::make('min_completed_orders_for_invite')
                            ->label(__('admin.fields.min_completed_orders_for_invite'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.min_completed_orders_for_invite'))
                            ->rushHelp(
                                'Delivered orders an invited friend must complete before the invite counts.',
                                'عدد الطلبات المسلّمة التي يجب أن يكملها المدعو حتى تُحتسب الدعوة.'
                            ),
                        Forms\Components\TextInput::make('invites_per_reward')
                            ->label(__('admin.fields.invites_per_reward'))
                            ->numeric()
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->validationAttribute(__('admin.fields.invites_per_reward'))
                            ->rushHelp(
                                'How many successful invites earn one reward.',
                                'عدد الدعوات الناجحة المطلوبة للحصول على مكافأة واحدة.'
                            ),
                        Forms\Components\TextInput::make('app_download_url')
                            ->label(__('admin.fields.app_download_url'))
                            ->url()
                            ->maxLength(500)
                            ->validationAttribute(__('admin.fields.app_download_url'))
                            ->rushHelp(
                                'Where invited friends download the customer app (store page or APK link).',
                                'رابط تنزيل تطبيق العميل للأصدقاء المدعوين (صفحة المتجر أو رابط APK).'
                            ),
                    ])
                    ->columns(3),
                // Hidden: drivers are now paid per order by distance (snapshotted on each
                // order). The flat amount only backs very old orders without a snapshot.
                Forms\Components\Section::make(__('admin.sections.driver_earnings'))
                    ->hidden()
                    ->schema([
                        Forms\Components\TextInput::make('earnings_per_delivery')
                            ->label(__('admin.fields.earnings_per_delivery'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.earnings_per_delivery'))
                            ->rushHelp(
                                'Flat AED paid to the driver for each completed delivery (snapshotted on the order).',
                                'مبلغ ثابت بالدرهم يُدفع للسائق عن كل توصيلة مكتملة (يُثبَّت على الطلب).'
                            ),
                    ]),
                Forms\Components\Section::make(__('admin.sections.order_offers'))
                    ->schema([
                        Forms\Components\TextInput::make('offer_timeout_minutes')
                            ->label(__('admin.fields.offer_timeout_minutes'))
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->validationAttribute(__('admin.fields.offer_timeout_minutes'))
                            ->rushHelp(
                                'Minutes to wait for a driver to accept. After this the order is cancelled and card payments are refunded.',
                                'دقائق الانتظار حتى يقبل سائق. بعدها يُلغى الطلب ويُسترد دفع البطاقة إن وُجد.'
                            ),
                        Forms\Components\TextInput::make('offer_renotify_minutes')
                            ->label(__('admin.fields.offer_renotify_minutes'))
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->validationAttribute(__('admin.fields.offer_renotify_minutes'))
                            ->rushHelp(
                                'How often to re-notify nearby approved online drivers while waiting (legacy; radius expand also renotifies).',
                                'كل كم دقيقة يُعاد إشعار السائقين القريبين (قديم؛ توسيع نصف القطر يعيد الإشعار أيضاً).'
                            ),
                        Forms\Components\TextInput::make('low_rating_threshold')
                            ->label(__('admin.fields.low_rating_threshold'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->maxValue(5)
                            ->step(0.1)
                            ->validationAttribute(__('admin.fields.low_rating_threshold'))
                            ->rushHelp(
                                'Drivers whose average customer rating is below this get new orders last, even when they are close. 0 turns this off.',
                                'السائقون الذين متوسط تقييمهم أقل من هذا الرقم يصلهم الطلب الجديد في الآخر حتى لو كانوا قريبين. 0 يوقف هذه الميزة.'
                            ),
                        Forms\Components\TextInput::make('low_rating_delay_minutes')
                            ->label(__('admin.fields.low_rating_delay_minutes'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.low_rating_delay_minutes'))
                            ->rushHelp(
                                'Minutes to wait before low-rated drivers are told about a new order.',
                                'عدد الدقائق قبل إرسال الطلب الجديد للسائقين ذوي التقييم المنخفض.'
                            ),
                        Forms\Components\TextInput::make('offer_expand_step_meters')
                            ->label(__('admin.fields.offer_expand_step_meters'))
                            ->numeric()
                            ->required()
                            ->minValue(1000)
                            ->validationAttribute(__('admin.fields.offer_expand_step_meters'))
                            ->rushHelp(
                                'Meters added to the offer search radius each expand tick (default 5000).',
                                'أمتار تُضاف لنصف قطر البحث عن السائقين في كل توسيع (افتراضي 5000).'
                            ),
                        Forms\Components\TextInput::make('max_offer_radius_meters')
                            ->label(__('admin.fields.max_offer_radius_meters'))
                            ->numeric()
                            ->required()
                            ->minValue(5000)
                            ->maxValue(100000)
                            ->rushHelp(
                                'Offers never search further than this (meters, default 20000).',
                                'أقصى مسافة للبحث عن سائقين بالمتر (افتراضي 20000).'
                            ),
                        Forms\Components\TextInput::make('offer_expand_interval_seconds')
                            ->label(__('admin.fields.offer_expand_interval_seconds'))
                            ->numeric()
                            ->required()
                            ->minValue(10)
                            ->validationAttribute(__('admin.fields.offer_expand_interval_seconds'))
                            ->rushHelp(
                                'Seconds between offer radius expansions (default 30).',
                                'ثوانٍ بين كل توسيع لنصف قطر العرض (افتراضي 30).'
                            ),
                        Forms\Components\TextInput::make('arrival_geofence_meters')
                            ->label(__('admin.fields.arrival_geofence_meters'))
                            ->numeric()
                            ->required()
                            ->minValue(50)
                            ->validationAttribute(__('admin.fields.arrival_geofence_meters'))
                            ->rushHelp(
                                'Max meters from stop for “I’ve arrived” (default 500).',
                                'أقصى أمتار من المحطة لـ «وصلت» (افتراضي 500).'
                            ),
                        Forms\Components\TextInput::make('dropoff_wait_minutes')
                            ->label(__('admin.fields.dropoff_wait_minutes'))
                            ->numeric()
                            ->required()
                            ->minValue(1)
                            ->validationAttribute(__('admin.fields.dropoff_wait_minutes'))
                            ->rushHelp(
                                'Minutes the driver must wait at dropoff before cancelling with a return fee.',
                                'دقائق انتظار السائق عند التسليم قبل الإلغاء برسوم إرجاع.'
                            ),
                        Forms\Components\TextInput::make('app_commission_aed')
                            ->label(__('admin.fields.app_commission_aed'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.app_commission_aed'))
                            ->rushHelp(
                                'Flat app commission included in fee breakdowns (default AED 5).',
                                'عمولة التطبيق الثابتة في بنود الرسوم (افتراضي 5 درهم).'
                            ),
                        Forms\Components\TextInput::make('min_order_fee')
                            ->label(__('admin.fields.min_order_fee'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.min_order_fee'))
                            ->rushHelp(
                                'Fixed AED added to every order on top of the per-km price. Example: 20 + (2 km × 10) = 40, plus the app commission. 0 turns it off.',
                                'مبلغ ثابت بالدرهم يُضاف لكل طلب فوق سعر الكيلومترات. مثال: 20 + (2 كم × 10) = 40، وتُضاف عمولة التطبيق. 0 يلغيه.'
                            ),
                        Forms\Components\TextInput::make('rush_fee_aed')
                            ->label(__('admin.fields.rush_fee_aed'))
                            ->numeric()
                            ->required()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.rush_fee_aed'))
                            ->rushHelp(
                                'Flat AED added to Rush In Minutes orders. It goes to the app and is deducted from the driver earnings, like the commission. 0 turns it off.',
                                'مبلغ ثابت بالدرهم يُضاف لطلبات Rush In Minutes. يذهب للتطبيق ويُخصم من أرباح السائق مثل العمولة. 0 يلغيه.'
                            ),
                        Forms\Components\TextInput::make('return_per_km_car')
                            ->label(__('admin.fields.return_per_km_car'))
                            ->numeric()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.return_per_km_car'))
                            ->rushHelp(
                                'AED per km charged when a car driver returns a package after the dropoff wait. Leave empty to use the normal car price.',
                                'سعر الكيلومتر بالدرهم عند إرجاع السيارة للطرد بعد انتهاء الانتظار. اتركه فارغاً لاستخدام سعر الذهاب.'
                            ),
                        Forms\Components\TextInput::make('return_per_km_motorcycle')
                            ->label(__('admin.fields.return_per_km_motorcycle'))
                            ->numeric()
                            ->minValue(0)
                            ->validationAttribute(__('admin.fields.return_per_km_motorcycle'))
                            ->rushHelp(
                                'AED per km charged when a motorcycle driver returns a package after the dropoff wait. Leave empty to use the normal price.',
                                'سعر الكيلومتر بالدرهم عند إرجاع الدراجة للطرد بعد انتهاء الانتظار. اتركه فارغاً لاستخدام سعر الذهاب.'
                            ),
                    ])
                    ->columns(2),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        app(LoyaltyService::class)->updateSettings([
            'aed_per_point' => $state['aed_per_point'],
            'invite_reward_points' => $state['invite_reward_points'],
            'min_completed_orders_for_invite' => $state['min_completed_orders_for_invite'],
            'invites_per_reward' => $state['invites_per_reward'],
        ]);

        app(DriverEarningsSettingsService::class)->update([
            'earnings_per_delivery' => $state['earnings_per_delivery'] ?? null,
        ]);

        AppSetting::setValue('app.download_url', (string) ($state['app_download_url'] ?? ''));
        AppSetting::setValue('order.offer_timeout_minutes', (string) (int) $state['offer_timeout_minutes']);
        AppSetting::setValue('order.offer_renotify_minutes', (string) (int) $state['offer_renotify_minutes']);
        AppSetting::setValue(\App\Business\Support\DriverRatingPriority::THRESHOLD_KEY, (string) round((float) ($state['low_rating_threshold'] ?? 2), 1));
        AppSetting::setValue(\App\Business\Support\DriverRatingPriority::DELAY_KEY, (string) (int) ($state['low_rating_delay_minutes'] ?? 2));
        AppSetting::setValue('order.offer_expand_step_meters', (string) (int) $state['offer_expand_step_meters']);
        AppSetting::setValue('order.max_offer_radius_meters', (string) (int) $state['max_offer_radius_meters']);
        AppSetting::setValue('order.offer_expand_interval_seconds', (string) (int) $state['offer_expand_interval_seconds']);
        AppSetting::setValue('order.arrival_geofence_meters', (string) (int) $state['arrival_geofence_meters']);
        AppSetting::setValue('order.dropoff_wait_minutes', (string) (int) $state['dropoff_wait_minutes']);
        AppSetting::setValue('order.app_commission_aed', (string) round((float) $state['app_commission_aed'], 2));
        AppSetting::setValue('order.min_order_fee', (string) round((float) $state['min_order_fee'], 2));
        AppSetting::setValue('order.rush_fee_aed', (string) round((float) $state['rush_fee_aed'], 2));
        foreach (['car', 'motorcycle'] as $vehicle) {
            $value = $state['return_per_km_'.$vehicle] ?? null;
            AppSetting::setValue('order.return_per_km_'.$vehicle, $value === null || $value === '' ? '' : (string) round((float) $value, 2));
        }
        // The apps read both fees from the services catalog.
        app(\App\Business\Cache\SmartCache::class)->forget(\App\Business\Cache\SmartCache::CATALOG_SERVICES);

        Notification::make()
            ->title(__('admin.settings_saved'))
            ->success()
            ->send();
    }
}
