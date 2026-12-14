<?php

namespace App\Filament\Resources;

use App\Data\Models\DriverWallet;
use App\Data\Models\UserRole;

use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\DriverWalletResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class DriverWalletResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'driver_wallets';
    }

    protected static function singularTranslationKey(): string
    {
        return 'driver_wallet';
    }

    protected static function navigationGroupKey(): string
    {
        return 'finance';
    }

    protected static ?string $model = DriverWallet::class;

    protected static ?string $navigationIcon = 'heroicon-o-wallet';



    protected static ?int $navigationSort = 3;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('user_id')
                ->relationship('user', 'name')
                ->disabled()
                ->rushHelp('Driver who owns this wallet.', 'السائق صاحب المحفظة.'),
            Forms\Components\TextInput::make('balance')->numeric()->disabled()
                ->rushHelp('Total credited balance in AED.', 'إجمالي الرصيد المضاف بالدرهم.'),
            Forms\Components\TextInput::make('pending_payout')->numeric()->disabled()
                ->rushHelp('Amount locked in pending payout requests.', 'المبلغ المحجوز في طلبات سحب معلّقة.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('user.name')->label(__('admin.fields.driver'))->searchable()->sortable(),
                Tables\Columns\TextColumn::make('user.phone')->label(__('admin.fields.phone'))->toggleable(),
                Tables\Columns\TextColumn::make('owner_type')
                    ->label(app()->getLocale() === 'ar' ? 'النوع' : 'Type')
                    ->badge()
                    ->state(fn (DriverWallet $record): string => (int) $record->user?->user_role_id === UserRole::DRIVER
                        ? (app()->getLocale() === 'ar' ? 'سائق' : 'Driver')
                        : (app()->getLocale() === 'ar' ? 'عميل' : 'Customer')),
                Tables\Columns\TextColumn::make('balance')->label(__('admin.fields.balance'))->money('AED')->sortable(),
                Tables\Columns\TextColumn::make('pending_payout')->label(__('admin.fields.pending_payout'))->money('AED')->sortable(),
                Tables\Columns\TextColumn::make('available')
                    ->label(__('admin.fields.available'))
                    ->state(fn (DriverWallet $record): string => number_format(
                        (float) $record->balance - (float) $record->pending_payout,
                        2
                    )),
                Tables\Columns\TextColumn::make('updated_at')->label(__('admin.fields.updated_at'))->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('owner')
                    ->label(app()->getLocale() === 'ar' ? 'النوع' : 'Type')
                    ->options(['driver' => app()->getLocale() === 'ar' ? 'سائقين' : 'Drivers', 'customer' => app()->getLocale() === 'ar' ? 'عملاء' : 'Customers'])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'driver' => $query->whereHas('user', fn ($q) => $q->where('user_role_id', UserRole::DRIVER)),
                        'customer' => $query->whereHas('user', fn ($q) => $q->where('user_role_id', '!=', UserRole::DRIVER)),
                        default => $query,
                    }),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageDriverWallets::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }
}
