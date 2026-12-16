<?php

namespace App\Filament\Support;

use App\Data\Models\OsProvider;
use App\Data\Models\UserRole;
use Filament\Forms;
use Filament\Tables;
use Illuminate\Database\Eloquent\Builder;

final class UserResourceSchema
{
    public static function formSchema(bool $includeRole = true): array
    {
        $schema = [];

        if ($includeRole) {
            $schema[] = Forms\Components\Section::make(__('admin.sections.role'))
                ->schema([
                    Forms\Components\Select::make('user_role_id')
                        ->label(__('admin.fields.role'))
                        ->options([
                            UserRole::PERSONAL => __('admin.roles.personal'),
                            UserRole::STORE => __('admin.roles.store'),
                            UserRole::DRIVER => __('admin.roles.driver'),
                            UserRole::ADMIN => __('admin.roles.admin'),
                        ])
                        ->required()
                        ->validationAttribute(__('admin.fields.role'))
                        ->rushHelp(
                            'Account type in Rush: customer, store, driver, or admin.',
                            'نوع الحساب في Rush: عميل، متجر، سائق، أو أدمن.'
                        ),
                ]);
        }

        $schema[] = Forms\Components\Section::make(__('admin.sections.account'))
            ->schema([
                Forms\Components\TextInput::make('public_id')->hidden()
                    ->disabled()
                    ->dehydrated(false)
                    ->visibleOn('edit')
                    ->rushHelp(
                        'Unique public identifier used by the mobile apps and APIs.',
                        'معرّف عام فريد تستخدمه التطبيقات وواجهات الـ API.'
                    ),
                Forms\Components\TextInput::make('name')
                    ->label(__('admin.fields.name'))
                    ->maxLength(255)
                    ->validationAttribute(__('admin.fields.name'))
                    ->rushHelp(
                        'Display name shown in the app and admin panel.',
                        'الاسم الظاهر في التطبيق ولوحة التحكم.'
                    ),
                Forms\Components\TextInput::make('email')
                    ->label(__('admin.fields.email'))
                    ->email()
                    ->maxLength(255)
                    ->validationAttribute(__('admin.fields.email'))
                    ->rushHelp(
                        'Login / contact email. Must be unique when set.',
                        'البريد الإلكتروني لتسجيل الدخول أو التواصل. يجب أن يكون فريدًا إن وُجد.'
                    ),
                Forms\Components\TextInput::make('phone')
                    ->label(__('admin.fields.phone'))
                    ->tel()
                    ->maxLength(32)
                    ->validationAttribute(__('admin.fields.phone'))
                    ->rushHelp(
                        'Phone number (UAE format preferred). Unique when set.',
                        'رقم الهاتف (يفضّل بصيغة الإمارات). يكون فريدًا إن وُجد.'
                    ),
                Forms\Components\TextInput::make('password')
                    ->label(__('admin.fields.password'))
                    ->password()
                    ->revealable()
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->maxLength(255)
                    ->validationAttribute(__('admin.fields.password'))
                    ->rushHelp(
                        'Password for Filament admin login. Leave empty on edit to keep current.',
                        'كلمة مرور دخول لوحة الأدمن. اتركها فارغة عند التعديل للإبقاء على الحالية.'
                    ),
                Forms\Components\Select::make('preferred_language')
                    ->label(__('admin.fields.preferred_language'))
                    ->options([
                        'en' => __('admin.langs.en'),
                        'ar' => __('admin.langs.ar'),
                    ])
                    ->required()
                    ->validationAttribute(__('admin.fields.preferred_language'))
                    ->rushHelp(
                        'Preferred UI language for the mobile app (en/ar).',
                        'لغة واجهة التطبيق المفضّلة (إنجليزي/عربي).'
                    ),
                Forms\Components\Select::make('os_provider_id')
                    ->label(__('admin.fields.auth_provider'))
                    ->options([
                        OsProvider::GOOGLE => __('admin.values.google'),
                        OsProvider::APPLE => __('admin.values.apple'),
                        OsProvider::PHONE => __('admin.values.phone'),
                    ])
                    ->required()
                    ->validationAttribute(__('admin.fields.auth_provider'))
                    ->rushHelp(
                        'How the user signed up: Google, Apple, or phone.',
                        'طريقة تسجيل الحساب: Google أو Apple أو الهاتف.'
                    ),
                Forms\Components\Toggle::make('push_notifications_enabled')
                    ->rushHelp(
                        'Whether the user allows push notifications.',
                        'هل يسمح المستخدم بإشعارات الدفع (Push).'
                    ),
            ])
            ->columns(2);

        $schema[] = Forms\Components\Section::make(__('admin.sections.loyalty_invite'))
            ->schema([
                Forms\Components\TextInput::make('invite_code')
                    ->maxLength(32)
                    ->rushHelp(
                        'Personal invite code others can use when registering.',
                        'كود الدعوة الشخصي الذي يستخدمه الآخرون عند التسجيل.'
                    ),
                Forms\Components\TextInput::make('loyalty_points')
                    ->numeric()
                    ->minValue(0)
                    ->rushHelp(
                        'Current loyalty points balance for discounts.',
                        'رصيد نقاط الولاء الحالي للخصومات.'
                    ),
                Forms\Components\Toggle::make('invite_reward_granted')
                    ->rushHelp(
                        'Whether the inviter already received the invite reward.',
                        'هل حصل الداعي بالفعل على مكافأة الدعوة.'
                    ),
                Forms\Components\DateTimePicker::make('terms_accepted_at')
                    ->rushHelp(
                        'When the user accepted Terms & Conditions.',
                        'متى وافق المستخدم على الشروط والأحكام.'
                    ),
                Forms\Components\DateTimePicker::make('phone_verified_at')
                    ->rushHelp(
                        'When the phone number was verified (if required).',
                        'متى تم التحقق من رقم الهاتف (إن لزم).'
                    ),
                Forms\Components\DateTimePicker::make('last_login_at')
                    ->disabled()
                    ->rushHelp(
                        'Last successful login timestamp (read-only).',
                        'آخر تسجيل دخول ناجح (للعرض فقط).'
                    ),
            ])
            ->columns(2);

        $schema[] = Forms\Components\Section::make(__('admin.sections.location'))
            ->schema([
                Forms\Components\TextInput::make('latitude')->hidden()
                    ->numeric()
                    ->rushHelp(
                        'Last known GPS latitude.',
                        'آخر خط عرض معروف من الـ GPS.'
                    ),
                Forms\Components\TextInput::make('longitude')->hidden()
                    ->numeric()
                    ->rushHelp(
                        'Last known GPS longitude.',
                        'آخر خط طول معروف من الـ GPS.'
                    ),
                Forms\Components\TextInput::make('h3_index')->hidden()
                    ->maxLength(32)
                    ->rushHelp(
                        'H3 hex index used to match nearby drivers.',
                        'مؤشر H3 المستخدم لمطابقة السائقين القريبين.'
                    ),
                Forms\Components\DateTimePicker::make('location_updated_at')
                    ->disabled()
                    ->rushHelp(
                        'When location was last updated (read-only).',
                        'متى تم تحديث الموقع آخر مرة (للعرض فقط).'
                    ),
                Forms\Components\TextInput::make('license_image_path')->hidden()
                    ->maxLength(500)
                    ->columnSpanFull()
                    ->rushHelp(
                        'R2 object path for store/company trade license image.',
                        'مسار صورة الرخصة التجارية للمتجر على R2.'
                    ),
                Forms\Components\TextInput::make('profile_image_path')->hidden()
                    ->maxLength(500)
                    ->columnSpanFull()
                    ->rushHelp(
                        'R2 object path for the profile photo.',
                        'مسار صورة الملف الشخصي على R2.'
                    ),
            ])
            ->columns(2);

        return $schema;
    }

    public static function tableColumns(bool $showRole = true): array
    {
        $columns = [
            Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->sortable()->toggleable(),
            Tables\Columns\TextColumn::make('public_id')->hidden()->label(__('admin.fields.public_id'))->searchable()->copyable()->toggleable(),
            Tables\Columns\TextColumn::make('name')->label(__('admin.fields.name'))->searchable()->sortable(),
            Tables\Columns\TextColumn::make('email')->label(__('admin.fields.email'))->searchable()->toggleable(),
            Tables\Columns\TextColumn::make('phone')->label(__('admin.fields.phone'))->searchable()->toggleable(),
        ];

        if ($showRole) {
            $columns[] = Tables\Columns\TextColumn::make('role.name')
                ->label(__('admin.fields.role'))
                ->badge()
                ->color(fn (?string $state): string => match (strtolower((string) $state)) {
                    'personal', 'customer' => 'info',
                    'store' => 'warning',
                    'driver' => 'success',
                    'admin' => 'danger',
                    default => 'gray',
                });
        }

        return [
            ...$columns,
            Tables\Columns\TextColumn::make('osProvider.name')->label(__('admin.fields.auth'))->toggleable(),
            Tables\Columns\TextColumn::make('preferred_language')->label(__('admin.fields.preferred_language'))->badge()->toggleable(),
            Tables\Columns\TextColumn::make('loyalty_points')->label(__('admin.fields.loyalty_points'))->sortable()->toggleable(),
            Tables\Columns\IconColumn::make('push_notifications_enabled')->label(__('admin.fields.push_notifications'))->boolean()->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('latitude')->hidden()->label(__('admin.fields.latitude'))->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('longitude')->hidden()->label(__('admin.fields.longitude'))->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('h3_index')->hidden()->label(__('admin.fields.h3_index'))->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('last_login_at')->label(__('admin.fields.last_login_at'))->dateTime()->sortable()->toggleable(),
            Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    public static function filters(bool $includeRole = true): array
    {
        $filters = [];

        if ($includeRole) {
            $filters[] = Tables\Filters\SelectFilter::make('user_role_id')
                ->label(__('admin.fields.role'))
                ->options([
                    UserRole::PERSONAL => __('admin.roles.personal'),
                    UserRole::STORE => __('admin.roles.store'),
                    UserRole::DRIVER => __('admin.roles.driver'),
                    UserRole::ADMIN => __('admin.roles.admin'),
                ]);
        }

        $filters[] = Tables\Filters\SelectFilter::make('os_provider_id')
            ->label(__('admin.fields.auth_provider'))
            ->options([
                OsProvider::GOOGLE => __('admin.values.google'),
                OsProvider::APPLE => __('admin.values.apple'),
                OsProvider::PHONE => __('admin.values.phone'),
            ]);

        $filters[] = Tables\Filters\SelectFilter::make('preferred_language')
            ->label(__('admin.fields.preferred_language'))
            ->options(['en' => 'English', 'ar' => 'العربية']);

        $filters[] = Tables\Filters\Filter::make('has_location')
            ->label(__('admin.fields.has_gps'))
            ->query(fn (Builder $query): Builder => $query->whereNotNull('latitude')->whereNotNull('longitude'));

        $filters[] = Tables\Filters\Filter::make('verified_phone')
            ->query(fn (Builder $query): Builder => $query->whereNotNull('phone_verified_at'));

        return $filters;
    }
}
