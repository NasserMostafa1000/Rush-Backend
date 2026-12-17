<?php

namespace App\Filament\Pages;

use App\Business\Support\AppVersionSettings;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/** Store links and forced-update rules for the customer and driver apps. */
class AppVersions extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path';

    protected static ?int $navigationSort = 92;

    protected static string $view = 'filament.pages.platform-settings';

    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('admin.nav.app_versions');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.catalog');
    }

    public function getTitle(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.nav.app_versions');
    }

    public function mount(): void
    {
        $state = [];
        foreach (AppVersionSettings::APPS as $app) {
            $state[$app] = AppVersionSettings::get($app);
        }
        $this->form->fill($state);
    }

    public function form(Form $form): Form
    {
        $sections = [];
        foreach (AppVersionSettings::APPS as $app) {
            $sections[] = Forms\Components\Section::make(__('admin.app_versions.app_'.$app))
                ->columns(2)
                ->schema([
                    $this->versionInput("{$app}.latest_version", 'latest_version'),
                    $this->versionInput("{$app}.min_version", 'min_version'),
                    Forms\Components\TextInput::make("{$app}.android_url")
                        ->label(__('admin.app_versions.android_url'))
                        ->url()
                        ->maxLength(500)
                        ->placeholder('https://play.google.com/store/apps/details?id=...'),
                    Forms\Components\TextInput::make("{$app}.ios_url")
                        ->label(__('admin.app_versions.ios_url'))
                        ->url()
                        ->maxLength(500)
                        ->placeholder('https://apps.apple.com/app/id...'),
                ]);
        }

        return $form
            ->schema([
                Forms\Components\Placeholder::make('help')
                    ->hiddenLabel()
                    ->content(__('admin.app_versions.help')),
                ...$sections,
            ])
            ->statePath('data');
    }

    private function versionInput(string $path, string $field): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make($path)
            ->label(__('admin.app_versions.'.$field))
            ->helperText(__('admin.app_versions.'.$field.'_hint'))
            ->placeholder('2.4.0')
            ->regex('/^\d+(\.\d+){0,3}$/')
            ->maxLength(20);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        foreach (AppVersionSettings::APPS as $app) {
            $values = $state[$app] ?? [];
            $min = trim((string) ($values['min_version'] ?? ''));
            $latest = trim((string) ($values['latest_version'] ?? ''));
            if ($min !== '' && $latest !== '' && version_compare($min, $latest, '>')) {
                Notification::make()->danger()->title(__('admin.app_versions.min_above_latest'))->send();

                return;
            }
        }
        foreach (AppVersionSettings::APPS as $app) {
            AppVersionSettings::save($app, $state[$app] ?? []);
        }

        Notification::make()->success()->title(__('admin.settings_saved'))->send();
    }
}
