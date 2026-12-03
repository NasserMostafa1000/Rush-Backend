<?php

namespace App\Filament\Pages;

use App\Business\Services\LegalContentService;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class LegalContentSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 91;

    protected static string $view = 'filament.pages.legal-content-settings';

    public ?array $data = [];

    public string $audience = 'driver';

    public string $doc = 'terms';

    public static function getNavigationLabel(): string
    {
        return __('admin.nav.legal_content');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.catalog');
    }

    public function getTitle(): string | \Illuminate\Contracts\Support\Htmlable
    {
        return __('admin.nav.legal_content');
    }

    public function mount(): void
    {
        $this->loadCurrent();
    }

    public function loadCurrent(): void
    {
        $legal = app(LegalContentService::class)->get($this->audience, $this->doc);
        $this->form->fill([
            'audience' => $this->audience,
            'doc' => $this->doc,
            'locales' => $legal['locales'],
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make(__('admin.sections.legal_selector'))
                    ->schema([
                        Forms\Components\Select::make('audience')
                            ->label(__('admin.fields.legal_audience'))
                            ->options([
                                'driver' => __('admin.roles.driver'),
                                'customer' => __('admin.roles.personal'),
                            ])
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                                $this->audience = (string) $state;
                                $this->doc = (string) $get('doc');
                                $this->loadCurrent();
                            }),
                        Forms\Components\Select::make('doc')
                            ->label(__('admin.fields.legal_doc'))
                            ->options([
                                'terms' => __('admin.fields.legal_terms'),
                                'privacy' => __('admin.fields.legal_privacy'),
                            ])
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                                $this->doc = (string) $state;
                                $this->audience = (string) $get('audience');
                                $this->loadCurrent();
                            }),
                    ])
                    ->columns(2),
                Forms\Components\Tabs::make('locales')
                    ->tabs([
                        Forms\Components\Tabs\Tab::make('English')
                            ->schema($this->localeSchema('en')),
                        Forms\Components\Tabs\Tab::make('العربية')
                            ->schema($this->localeSchema('ar')),
                    ]),
            ])
            ->statePath('data');
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    private function localeSchema(string $locale): array
    {
        return [
            Forms\Components\TextInput::make("locales.{$locale}.title")
                ->label(__('admin.fields.legal_title'))
                ->required()
                ->maxLength(180),
            Forms\Components\TextInput::make("locales.{$locale}.notice_label")
                ->label(__('admin.fields.legal_notice_label'))
                ->maxLength(120),
            Forms\Components\Textarea::make("locales.{$locale}.notice")
                ->label(__('admin.fields.legal_notice'))
                ->rows(3)
                ->columnSpanFull(),
            Forms\Components\Repeater::make("locales.{$locale}.sections")
                ->label(__('admin.fields.legal_sections'))
                ->schema([
                    Forms\Components\TextInput::make('title')
                        ->label(__('admin.fields.legal_section_title'))
                        ->required(),
                    Forms\Components\Textarea::make('body')
                        ->label(__('admin.fields.legal_section_body'))
                        ->rows(3)
                        ->required()
                        ->columnSpanFull(),
                ])
                ->defaultItems(1)
                ->collapsible()
                ->itemLabel(fn (array $state): ?string => $state['title'] ?? null)
                ->columnSpanFull(),
            Forms\Components\TextInput::make("locales.{$locale}.footer_title")
                ->label(__('admin.fields.legal_footer_title'))
                ->maxLength(120),
            Forms\Components\TextInput::make("locales.{$locale}.footer_tagline")
                ->label(__('admin.fields.legal_footer_tagline'))
                ->maxLength(180),
        ];
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $this->audience = (string) ($state['audience'] ?? $this->audience);
        $this->doc = (string) ($state['doc'] ?? $this->doc);

        app(LegalContentService::class)->update($this->audience, $this->doc, [
            'locales' => $state['locales'] ?? [],
        ]);

        Notification::make()
            ->title(__('admin.settings_saved'))
            ->success()
            ->send();

        $this->loadCurrent();
    }
}
