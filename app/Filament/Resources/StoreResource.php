<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasTranslatedNavigation;

use App\Business\Support\InviteCode;
use App\Data\Models\OsProvider;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Resources\StoreResource\Pages;
use App\Filament\Support\UserResourceSchema;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class StoreResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'stores';
    }

    protected static function singularTranslationKey(): string
    {
        return 'store';
    }

    protected static function navigationGroupKey(): string
    {
        return 'people';
    }

    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';





    protected static ?string $slug = 'stores';

    protected static ?int $navigationSort = 3;

    public static function getRecordRouteKeyName(): ?string
    {
        return 'public_id';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('user_role_id', UserRole::STORE)
            ->with(['role', 'osProvider']);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            ...UserResourceSchema::formSchema(includeRole: false),
            Forms\Components\Section::make(__('admin.sections.store_license'))
                ->schema([
                    Forms\Components\TextInput::make('license_image_path')
                        ->label(__('admin.fields.license_image_path'))
                        ->columnSpanFull()
                        ->rushHelp(
                            'R2 path of the store trade license image (required on store signup).',
                            'مسار R2 لصورة الرخصة التجارية للمتجر (مطلوبة عند تسجيل المتجر).'
                        ),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ...UserResourceSchema::tableColumns(showRole: false),
                Tables\Columns\TextColumn::make('license_image_path')
                    ->label(__('admin.fields.license'))
                    ->limit(24)
                    ->toggleable(),
                Tables\Columns\TextColumn::make('orders_count')
                    ->counts('orders')
                    ->label(__('admin.fields.orders_count'))
                    ->sortable(),
            ])
            ->filters([
                ...UserResourceSchema::filters(includeRole: false),
                Tables\Filters\Filter::make('has_license')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('license_image_path')->where('license_image_path', '!=', '')),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStores::route('/'),
            'create' => Pages\CreateStore::route('/create'),
            'view' => Pages\ViewStore::route('/{record}'),
            'edit' => Pages\EditStore::route('/{record}/edit'),
        ];
    }

    public static function mutateFormDataBeforeCreate(array $data): array
    {
        $data['public_id'] = (string) Str::ulid();
        $data['invite_code'] = $data['invite_code'] ?? InviteCode::generate();
        $data['user_role_id'] = UserRole::STORE;
        $data['os_provider_id'] = $data['os_provider_id'] ?? OsProvider::PHONE;
        $data['preferred_language'] = $data['preferred_language'] ?? 'en';

        return $data;
    }
}
