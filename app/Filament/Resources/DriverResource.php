<?php

namespace App\Filament\Resources;

use App\Business\Support\InviteCode;
use App\Data\Models\OsProvider;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\DriverResource\Pages;
use App\Filament\Resources\DriverResource\RelationManagers;
use App\Filament\Resources\DriverResource\Schemas\DriverFormSchema;
use App\Filament\Resources\DriverResource\Schemas\DriverInfolistSchema;
use App\Filament\Resources\DriverResource\Schemas\DriverTableSchema;
use Filament\Forms\Form;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class DriverResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'drivers';
    }

    protected static function singularTranslationKey(): string
    {
        return 'driver';
    }

    protected static function navigationGroupKey(): string
    {
        return 'people';
    }

    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?string $slug = 'drivers';

    protected static ?int $navigationSort = 4;

    public static function getRecordRouteKeyName(): ?string
    {
        return 'public_id';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('user_role_id', UserRole::DRIVER)
            ->addSelect([
                'rating_avg' => \App\Data\Models\Order::query()
                    ->selectRaw('ROUND(AVG(rating), 1)')
                    ->whereColumn('orders.driver_id', 'users.id')
                    ->whereNotNull('rating'),
                'rating_count' => \App\Data\Models\Order::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('orders.driver_id', 'users.id')
                    ->whereNotNull('rating'),
            ])
            ->with([
                'role',
                'osProvider',
                'driverProfile',
                'driverVehicles.transportation',
            ]);
    }

    public static function form(Form $form): Form
    {
        return DriverFormSchema::configure($form);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return DriverInfolistSchema::configure($infolist);
    }

    public static function table(Table $table): Table
    {
        return DriverTableSchema::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\DriverVehiclesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDrivers::route('/'),
            'create' => Pages\CreateDriver::route('/create'),
            'view' => Pages\ViewDriver::route('/{record}'),
            'edit' => Pages\EditDriver::route('/{record}/edit'),
        ];
    }

    public static function mutateFormDataBeforeCreate(array $data): array
    {
        $data['public_id'] = (string) Str::ulid();
        $data['invite_code'] = $data['invite_code'] ?? InviteCode::generate();
        $data['user_role_id'] = UserRole::DRIVER;
        $data['os_provider_id'] = $data['os_provider_id'] ?? OsProvider::PHONE;
        $data['preferred_language'] = $data['preferred_language'] ?? 'en';

        return $data;
    }
}
