<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;
use Filament\Support\Enums\MaxWidth;

/** Kept for deep links; the live UI is the Ask AI side drawer on every admin page. */
class AiAgent extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'ai-agent';

    protected static string $view = 'filament.pages.ai-agent';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.agent.nav');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }

    public function getTitle(): string
    {
        return __('admin.agent.title');
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getMaxContentWidth(): MaxWidth
    {
        return MaxWidth::Full;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $user = auth()->user();

        return [
            'configured' => filled(config('dindex.api_key')),
            'config' => [
                'csrf' => csrf_token(),
                'name' => (string) str((string) $user?->name)->trim()->before(' '),
                'routes' => [
                    'chat' => route('admin.agent.chat'),
                    'voice' => route('admin.agent.voice'),
                    'conversations' => route('admin.agent.conversations'),
                    'messages' => route('admin.agent.messages', ['conversation' => '__ID__']),
                ],
            ],
        ];
    }
}
