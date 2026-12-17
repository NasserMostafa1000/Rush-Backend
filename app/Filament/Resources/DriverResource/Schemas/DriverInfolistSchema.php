<?php

namespace App\Filament\Resources\DriverResource\Schemas;

use Filament\Infolists;
use Filament\Infolists\Infolist;

final class DriverInfolistSchema
{
    public static function configure(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\ViewEntry::make('driver_card')
                ->label('')
                ->view('filament.resources.drivers.profile-card')
                ->viewData(fn (Infolists\Components\ViewEntry $component): array => [
                    'record' => $component->getRecord(),
                ])
                ->columnSpanFull(),

            Infolists\Components\TextEntry::make('customer_rating')
                ->label(__('admin.fields.rating'))
                ->state(function ($record): string {
                    $s = \App\Business\Support\DriverRatingPriority::summary((int) $record->id);

                    return $s['avg'] === null
                        ? __('admin.rating.none')
                        : '★ '.number_format($s['avg'], 1).' · '.__('admin.rating.count', ['n' => $s['count']]);
                })
                ->badge()
                ->color(function ($record): string {
                    $avg = \App\Business\Support\DriverRatingPriority::summary((int) $record->id)['avg'];

                    return match (true) {
                        $avg === null => 'gray',
                        $avg < \App\Business\Support\DriverRatingPriority::threshold() => 'danger',
                        $avg < 4 => 'warning',
                        default => 'success',
                    };
                })
                ->helperText(fn ($record): ?string => \App\Business\Support\DriverRatingPriority::isLowRated((int) $record->id)
                    ? __('admin.rating.low_hint', ['min' => \App\Business\Support\DriverRatingPriority::delayMinutes()])
                    : null),

            Infolists\Components\Section::make(__('admin.driver_changes.section'))
                ->icon('heroicon-o-arrow-path')
                ->visible(fn ($record): bool => ! empty($record?->driverProfile?->pending_changes))
                ->schema([
                    Infolists\Components\ViewEntry::make('pending_changes')
                        ->label('')
                        ->view('filament.resources.drivers.pending-changes')
                        ->viewData(fn (Infolists\Components\ViewEntry $component): array => [
                            'record' => $component->getRecord(),
                        ])
                        ->columnSpanFull(),
                ]),

            Infolists\Components\Section::make(__('admin.sections.driver_documents'))
                ->description(__('admin.sections.driver_documents_help'))
                ->schema([
                    Infolists\Components\ViewEntry::make('documents_gallery')
                        ->label('')
                        ->view('filament.resources.drivers.documents-gallery')
                        ->viewData(fn (Infolists\Components\ViewEntry $component): array => [
                            'record' => $component->getRecord(),
                        ])
                        ->columnSpanFull(),
                ]),

            Infolists\Components\Section::make(__('admin.ai_check.section'))
                ->icon('heroicon-o-sparkles')
                ->visible(fn (): bool => (bool) config('rush.admin_ai_enabled'))
                ->schema([
                    Infolists\Components\ViewEntry::make('ai_check')
                        ->label('')
                        ->view('filament.resources.drivers.ai-check')
                        ->viewData(fn (Infolists\Components\ViewEntry $component): array => [
                            'profile' => $component->getRecord()?->driverProfile,
                        ])
                        ->columnSpanFull(),
                ]),

            Infolists\Components\Section::make(__('admin.sections.driver_details'))
                ->schema([
                    Infolists\Components\TextEntry::make('name')->label(__('admin.fields.name')),
                    Infolists\Components\TextEntry::make('phone')->label(__('admin.fields.phone'))->copyable(),
                    Infolists\Components\TextEntry::make('email')->label(__('admin.fields.email'))->copyable(),
                    Infolists\Components\TextEntry::make('preferred_language')
                        ->label(__('admin.fields.preferred_language'))
                        ->formatStateUsing(fn (?string $state): string => match ($state) {
                            'ar' => __('admin.langs.ar'),
                            'en' => __('admin.langs.en'),
                            default => $state ?: '—',
                        })
                        ->badge(),
                    Infolists\Components\TextEntry::make('public_id')->hidden()->label(__('admin.fields.public_id'))->copyable(),
                    Infolists\Components\TextEntry::make('driverProfile.national_id_number')
                        ->label(__('admin.fields.national_id_number')),
                    Infolists\Components\TextEntry::make('driverProfile.service_area')
                        ->label(__('admin.fields.area')),
                    Infolists\Components\TextEntry::make('driverProfile.emergency_contact_name')
                        ->label(__('admin.fields.emergency_contact_name')),
                    Infolists\Components\TextEntry::make('driverProfile.emergency_contact_phone')
                        ->label(__('admin.fields.emergency_contact_phone')),
                    Infolists\Components\TextEntry::make('driverProfile.bank_name')
                        ->label(__('admin.fields.bank_name')),
                    Infolists\Components\TextEntry::make('driverProfile.iban')
                        ->label(__('admin.fields.iban'))
                        ->copyable(),
                    Infolists\Components\TextEntry::make('driverProfile.ziina_payment_link')
                        ->label(__('admin.fields.ziina_payment_link'))
                        ->columnSpanFull()
                        ->url(fn (?string $state): ?string => filled($state) ? $state : null, true),
                    Infolists\Components\TextEntry::make('driverProfile.verification_note')
                        ->label(__('admin.fields.verification_note'))
                        ->columnSpanFull()
                        ->placeholder('—'),
                ])
                ->columns(2),
        ]);
    }
}
