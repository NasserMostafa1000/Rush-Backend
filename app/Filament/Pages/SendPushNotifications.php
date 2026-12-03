<?php

namespace App\Filament\Pages;

use App\Business\Services\NotificationService;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class SendPushNotifications extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?int $navigationSort = 35;

    protected static string $view = 'filament.pages.send-push-notifications';

    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('admin.nav.send_notifications');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public function getTitle(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.nav.send_notifications');
    }

    public function mount(): void
    {
        $this->form->fill([
            'audience' => 'all',
            'title_en' => '',
            'title_ar' => '',
            'body_en' => '',
            'body_ar' => '',
            'route' => '',
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make(__('admin.sections.send_notifications'))
                    ->description(__('admin.sections.send_notifications_help'))
                    ->schema([
                        Forms\Components\Select::make('audience')
                            ->label(__('admin.fields.notification_audience'))
                            ->options([
                                'all' => __('admin.notification_audience.all'),
                                'customers' => __('admin.notification_audience.customers'),
                                'stores' => __('admin.notification_audience.stores'),
                                'customers_and_stores' => __('admin.notification_audience.customers_and_stores'),
                                'drivers' => __('admin.notification_audience.drivers'),
                            ])
                            ->required()
                            ->live()
                            ->helperText(function (Get $get): string {
                                $count = app(NotificationService::class)
                                    ->countBroadcastAudience((string) ($get('audience') ?: 'all'));

                                return __('admin.fields.notification_recipients', ['count' => $count]);
                            }),
                        Forms\Components\TextInput::make('route')
                            ->label(__('admin.fields.notification_route'))
                            ->placeholder('/home')
                            ->maxLength(180),
                    ])
                    ->columns(2),
                Forms\Components\Tabs::make('locales')
                    ->tabs([
                        Forms\Components\Tabs\Tab::make('English')
                            ->schema([
                                Forms\Components\TextInput::make('title_en')
                                    ->label(__('admin.fields.notification_title').' (EN)')
                                    ->required()
                                    ->maxLength(120),
                                Forms\Components\Textarea::make('body_en')
                                    ->label(__('admin.fields.notification_body').' (EN)')
                                    ->required()
                                    ->rows(4)
                                    ->maxLength(1000),
                            ]),
                        Forms\Components\Tabs\Tab::make('العربية')
                            ->schema([
                                Forms\Components\TextInput::make('title_ar')
                                    ->label(__('admin.fields.notification_title').' (AR)')
                                    ->required()
                                    ->maxLength(120)
                                    ->extraInputAttributes(['dir' => 'rtl']),
                                Forms\Components\Textarea::make('body_ar')
                                    ->label(__('admin.fields.notification_body').' (AR)')
                                    ->required()
                                    ->rows(4)
                                    ->maxLength(1000)
                                    ->extraInputAttributes(['dir' => 'rtl']),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function send(): void
    {
        $data = $this->form->getState();
        $result = app(NotificationService::class)->queueAdminBroadcast([
            'audience' => (string) $data['audience'],
            'title_en' => (string) $data['title_en'],
            'title_ar' => (string) $data['title_ar'],
            'body_en' => (string) $data['body_en'],
            'body_ar' => (string) $data['body_ar'],
            'route' => filled($data['route'] ?? null) ? (string) $data['route'] : null,
        ]);

        Notification::make()
            ->title(__('admin.notifications_queued_title'))
            ->body(__('admin.notifications_queued_body', [
                'count' => $result['recipients'],
            ]))
            ->success()
            ->send();

        $this->form->fill([
            'audience' => $data['audience'],
            'title_en' => '',
            'title_ar' => '',
            'body_en' => '',
            'body_ar' => '',
            'route' => $data['route'] ?? '',
        ]);
    }
}
