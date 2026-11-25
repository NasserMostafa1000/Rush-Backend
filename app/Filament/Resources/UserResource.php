<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasTranslatedNavigation;

use App\Business\Support\InviteCode;
use App\Data\Models\OsProvider;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Resources\UserResource\Pages;
use App\Filament\Support\UserResourceSchema;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class UserResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'users';
    }

    protected static function singularTranslationKey(): string
    {
        return 'user';
    }

    protected static function navigationGroupKey(): string
    {
        return 'people';
    }

    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-users';



    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getRecordRouteKeyName(): ?string
    {
        return 'public_id';
    }

    public static function form(Form $form): Form
    {
        return $form->schema(UserResourceSchema::formSchema(includeRole: true));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns(UserResourceSchema::tableColumns(showRole: true))
            ->filters(UserResourceSchema::filters(includeRole: true))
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

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'view' => Pages\ViewUser::route('/{record}'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    public static function mutateFormDataBeforeCreate(array $data): array
    {
        $data['public_id'] = $data['public_id'] ?? (string) Str::ulid();
        $data['invite_code'] = $data['invite_code'] ?? InviteCode::generate();
        $data['user_role_id'] = $data['user_role_id'] ?? UserRole::PERSONAL;
        $data['os_provider_id'] = $data['os_provider_id'] ?? OsProvider::PHONE;
        $data['preferred_language'] = $data['preferred_language'] ?? 'en';
        $data['push_notifications_enabled'] = $data['push_notifications_enabled'] ?? true;

        return $data;
    }
}
