<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasTranslatedNavigation;

use App\Business\Services\DriverService;
use App\Business\Support\InviteCode;
use App\Data\Models\DriverProfile;
use App\Data\Models\OsProvider;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Resources\DriverResource\Pages;
use App\Filament\Resources\DriverResource\RelationManagers;
use App\Filament\Support\UserResourceSchema;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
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
            ->with([
                'role',
                'osProvider',
                'driverProfile',
                'driverVehicles.transportation',
            ]);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            ...UserResourceSchema::formSchema(includeRole: false),
            Forms\Components\Section::make(__('admin.sections.driver_profile'))
                ->relationship('driverProfile')
                ->schema([
                    Forms\Components\Select::make('verification_status')
                        ->options([
                            DriverProfile::STATUS_INCOMPLETE => 'Incomplete',
                            DriverProfile::STATUS_UNDER_REVIEW => 'Under review',
                            DriverProfile::STATUS_APPROVED => 'Approved',
                            DriverProfile::STATUS_REJECTED => 'Rejected',
                        ])
                        ->required()
                        ->rushHelp(
                            'Admin verification status. Only approved drivers can go online and receive offers.',
                            'حالة التحقق. السائق المعتمد فقط يمكنه الأونلاين واستقبال العروض.'
                        ),
                    Forms\Components\Textarea::make('verification_note')
                        ->rows(2)
                        ->columnSpanFull()
                        ->rushHelp(
                            'Internal note for approve/reject decisions.',
                            'ملاحظة داخلية لقرار القبول أو الرفض.'
                        ),
                    Forms\Components\TextInput::make('national_id_number')
                        ->rushHelp('Emirates ID / national ID number.', 'رقم الهوية الوطنية / الإماراتية.'),
                    Forms\Components\TextInput::make('service_area')
                        ->rushHelp('City/area the driver covers.', 'المدينة أو المنطقة التي يغطيها السائق.'),
                    Forms\Components\TextInput::make('emergency_contact_name')
                        ->rushHelp('Emergency contact full name.', 'اسم جهة اتصال الطوارئ.'),
                    Forms\Components\TextInput::make('emergency_contact_phone')
                        ->rushHelp('Emergency contact phone.', 'هاتف جهة اتصال الطوارئ.'),
                    Forms\Components\TextInput::make('bank_name')
                        ->rushHelp('Bank name for payouts.', 'اسم البنك للتحويلات.'),
                    Forms\Components\TextInput::make('iban')
                        ->rushHelp('IBAN for driver payouts.', 'الآيبان لتحويل أرباح السائق.'),
                    Forms\Components\TextInput::make('ziina_payment_link')
                        ->columnSpanFull()
                        ->rushHelp('Optional Ziina payment link for payouts.', 'رابط زيينة اختياري للمدفوعات.'),
                    Forms\Components\Toggle::make('is_online')
                        ->rushHelp(
                            'Whether the driver is currently online and can receive orders.',
                            'هل السائق أونلاين حاليًا ويمكنه استقبال الطلبات.'
                        ),
                    Forms\Components\DateTimePicker::make('submitted_at')
                        ->rushHelp('When the driver submitted documents for review.', 'متى أرسل السائق مستنداته للمراجعة.'),
                    Forms\Components\DateTimePicker::make('verified_at')
                        ->rushHelp('When the driver was approved.', 'متى تم اعتماد السائق.'),
                    Forms\Components\TextInput::make('last_latitude')
                        ->numeric()
                        ->rushHelp('Last GPS latitude from the driver app.', 'آخر خط عرض من تطبيق السائق.'),
                    Forms\Components\TextInput::make('last_longitude')
                        ->numeric()
                        ->rushHelp('Last GPS longitude from the driver app.', 'آخر خط طول من تطبيق السائق.'),
                    Forms\Components\DateTimePicker::make('last_online_at')
                        ->rushHelp('Last time the driver was marked online.', 'آخر مرة كان السائق أونلاين.'),
                    Forms\Components\TextInput::make('national_id_front_path')
                        ->columnSpanFull()
                        ->rushHelp('R2 path: national ID front image.', 'مسار R2 لصورة وجه الهوية.'),
                    Forms\Components\TextInput::make('national_id_back_path')
                        ->columnSpanFull()
                        ->rushHelp('R2 path: national ID back image.', 'مسار R2 لصورة ظهر الهوية.'),
                    Forms\Components\TextInput::make('personal_photo_path')
                        ->columnSpanFull()
                        ->rushHelp('R2 path: personal photo.', 'مسار R2 للصورة الشخصية.'),
                    Forms\Components\TextInput::make('driving_license_front_path')
                        ->columnSpanFull()
                        ->rushHelp('R2 path: driving license front.', 'مسار R2 لوجه رخصة القيادة.'),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('public_id')->label(__('admin.fields.public_id'))->searchable()->copyable()->toggleable(),
                Tables\Columns\TextColumn::make('name')->label(__('admin.fields.name'))->searchable()->sortable(),
                Tables\Columns\TextColumn::make('phone')->label(__('admin.fields.phone'))->searchable(),
                Tables\Columns\TextColumn::make('email')->label(__('admin.fields.email'))->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('driverProfile.verification_status')
                    ->label(__('admin.fields.verification'))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        DriverProfile::STATUS_APPROVED => 'success',
                        DriverProfile::STATUS_UNDER_REVIEW => 'warning',
                        DriverProfile::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\IconColumn::make('driverProfile.is_online')
                    ->label(__('admin.fields.online'))
                    ->boolean(),
                Tables\Columns\TextColumn::make('current_vehicle')
                    ->label(__('admin.fields.vehicle_type'))
                    ->state(function (User $record): string {
                        $vehicle = $record->driverVehicles->firstWhere('is_current', true)
                            ?? $record->driverVehicles->first();

                        return $vehicle?->transportation?->label
                            ?? $vehicle?->transportation?->code
                            ?? '—';
                    }),
                Tables\Columns\TextColumn::make('vehicle_details')
                    ->label(__('admin.fields.vehicle'))
                    ->state(function (User $record): string {
                        $vehicle = $record->driverVehicles->firstWhere('is_current', true)
                            ?? $record->driverVehicles->first();
                        if (! $vehicle) {
                            return '—';
                        }

                        return trim(implode(' · ', array_filter([
                            $vehicle->model,
                            $vehicle->color,
                            $vehicle->plate_number,
                        ]))) ?: '—';
                    })
                    ->wrap(),
                Tables\Columns\TextColumn::make('driverProfile.service_area')->label(__('admin.fields.area'))->toggleable(),
                Tables\Columns\TextColumn::make('driverProfile.iban')->label(__('admin.fields.iban'))->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('last_login_at')->label(__('admin.fields.last_login_at'))->dateTime()->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('verification_status')
                    ->label(__('admin.fields.verification'))
                    ->options([
                        DriverProfile::STATUS_INCOMPLETE => 'Incomplete',
                        DriverProfile::STATUS_UNDER_REVIEW => 'Under review',
                        DriverProfile::STATUS_APPROVED => 'Approved',
                        DriverProfile::STATUS_REJECTED => 'Rejected',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->whereHas('driverProfile', fn (Builder $q) => $q->where('verification_status', $data['value']));
                    }),
                Tables\Filters\TernaryFilter::make('is_online')
                    ->label(__('admin.fields.online'))
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('driverProfile', fn (Builder $q) => $q->where('is_online', true)),
                        false: fn (Builder $query) => $query->whereHas('driverProfile', fn (Builder $q) => $q->where('is_online', false)),
                    ),
                Tables\Filters\SelectFilter::make('vehicle_type')
                    ->label(__('admin.fields.vehicle_type'))
                    ->options([
                        ServiceTransportation::CAR => 'Car',
                        ServiceTransportation::MOTORCYCLE => 'Motorcycle',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->whereHas('driverVehicles', function (Builder $q) use ($data) {
                            $q->where('is_current', true)
                                ->where('service_transportation_id', $data['value']);
                        });
                    }),
                Tables\Filters\SelectFilter::make('os_provider_id')
                    ->label(__('admin.fields.auth_provider'))
                    ->options([
                        OsProvider::GOOGLE => 'Google',
                        OsProvider::APPLE => 'Apple',
                        OsProvider::PHONE => 'Phone',
                    ]),
                Tables\Filters\Filter::make('has_vehicle')
                    ->query(fn (Builder $query): Builder => $query->whereHas('driverVehicles')),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label(__('admin.actions.approve'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (User $record): bool => $record->driverProfile?->verification_status !== DriverProfile::STATUS_APPROVED)
                    ->requiresConfirmation()
                    ->action(function (User $record): void {
                        app(DriverService::class)->setVerificationStatus($record, DriverProfile::STATUS_APPROVED);
                        Notification::make()->title('Driver approved')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label(__('admin.actions.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->form([
                        Forms\Components\Textarea::make('note')->label(__('admin.fields.rejection_note'))->required(),
                    ])
                    ->action(function (User $record, array $data): void {
                        app(DriverService::class)->setVerificationStatus(
                            $record,
                            DriverProfile::STATUS_REJECTED,
                            $data['note'] ?? null,
                        );
                        Notification::make()->title('Driver rejected')->danger()->send();
                    }),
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
