<?php

namespace App\Filament\Resources;

use App\Business\Support\InviteCode;

use App\Data\Models\OsProvider;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\CustomerResource\Pages;
use App\Filament\Support\UserResourceSchema;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class CustomerResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'customers';
    }

    protected static function singularTranslationKey(): string
    {
        return 'customer';
    }

    protected static function navigationGroupKey(): string
    {
        return 'people';
    }

    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-user';





    protected static ?string $slug = 'customers';

    protected static ?int $navigationSort = 2;

    public static function getRecordRouteKeyName(): ?string
    {
        return 'public_id';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('user_role_id', UserRole::PERSONAL)
            ->with(['role', 'osProvider']);
    }

    public static function form(Form $form): Form
    {
        return $form->schema(UserResourceSchema::formSchema(includeRole: false));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ...UserResourceSchema::tableColumns(showRole: false),
                Tables\Columns\TextColumn::make('orders_count')
                    ->counts('orders')
                    ->label(__('admin.fields.orders_count'))
                    ->sortable(),
            ])
            ->filters(UserResourceSchema::filters(includeRole: false))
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
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'view' => Pages\ViewCustomer::route('/{record}'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }

    public static function mutateFormDataBeforeCreate(array $data): array
    {
        $data['public_id'] = (string) Str::ulid();
        $data['invite_code'] = $data['invite_code'] ?? InviteCode::generate();
        $data['user_role_id'] = UserRole::PERSONAL;
        $data['os_provider_id'] = $data['os_provider_id'] ?? OsProvider::PHONE;
        $data['preferred_language'] = $data['preferred_language'] ?? 'en';

        return $data;
    }
}
