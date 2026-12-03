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
                Forms\Components\Section::make(__('admin.sections.driver_earnings'))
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
                                'How often to re-notify nearby approved online drivers while waiting.',
                                'كل كم دقيقة يُعاد إشعار السائقين القريبين المعتمدين والأونلاين أثناء الانتظار.'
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
            'earnings_per_delivery' => $state['earnings_per_delivery'],
        ]);

        AppSetting::setValue('app.download_url', (string) ($state['app_download_url'] ?? ''));
        AppSetting::setValue('order.offer_timeout_minutes', (string) (int) $state['offer_timeout_minutes']);
        AppSetting::setValue('order.offer_renotify_minutes', (string) (int) $state['offer_renotify_minutes']);

        Notification::make()
            ->title(__('admin.settings_saved'))
            ->success()
            ->send();
    }
}
