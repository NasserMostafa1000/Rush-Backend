<?php

namespace App\Filament\Resources;

use App\Data\Models\PromoCode;

use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\PromoCodeResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class PromoCodeResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'promo_codes';
    }

    protected static function singularTranslationKey(): string
    {
        return 'promo_code';
    }

    protected static function navigationGroupKey(): string
    {
        return 'operations';
    }

    protected static ?string $model = PromoCode::class;

    protected static ?string $navigationIcon = 'heroicon-o-ticket';


    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')
                ->label(__('admin.fields.code'))
                ->required()
                ->unique(ignoreRecord: true)
                ->maxLength(64)
                ->validationAttribute(__('admin.fields.code'))
                ->dehydrateStateUsing(fn (?string $state) => strtoupper(trim((string) $state)))
                ->rushHelp(
                    'Promo code the customer enters at checkout (saved in UPPERCASE).',
                    'كود الخصم الذي يدخله العميل عند الدفع (يُحفظ بأحرف كبيرة).'
                ),
            Forms\Components\Select::make('type')
                ->label(__('admin.fields.type'))
                ->options(['fixed' => __('admin.values.fixed_aed'), 'percent' => __('admin.values.percent')])
                ->required()
                ->validationAttribute(__('admin.fields.type'))
                ->rushHelp(
                    'Fixed = flat AED amount. Percent = percentage of the subtotal.',
                    'Fixed = مبلغ ثابت بالدرهم. Percent = نسبة مئوية من المجموع الفرعي.'
                ),
            Forms\Components\TextInput::make('value')
                ->label(__('admin.fields.value'))
                ->numeric()
                ->required()
                ->minValue(0)
                ->validationAttribute(__('admin.fields.value'))
                ->rushHelp(
                    'Discount value: AED if Fixed, or percent number if Percent (e.g. 15 = 15%).',
                    'قيمة الخصم: بالدرهم إذا Fixed، أو رقم النسبة إذا Percent (مثل 15 = 15%).'
                ),
            Forms\Components\TextInput::make('max_redemptions')
                ->label(__('admin.fields.max_redemptions'))
                ->numeric()
                ->minValue(1)
                ->validationAttribute(__('admin.fields.max_redemptions'))
                ->rushHelp(
                    'Maximum total uses across all customers. Leave empty for unlimited.',
                    'أقصى عدد مرات استخدام للكود إجمالًا. اتركه فارغًا بلا حد.'
                ),
            Forms\Components\TextInput::make('times_redeemed')
                ->label(__('admin.fields.times_redeemed'))
                ->numeric()
                ->disabled()
                ->dehydrated(false)
                ->rushHelp(
                    'How many times this code has already been used (read-only).',
                    'كم مرة استُخدم هذا الكود بالفعل (للعرض فقط).'
                ),
            Forms\Components\Toggle::make('is_active')
                ->label(__('admin.fields.is_active'))
                ->default(true)
                ->rushHelp(
                    'Turn off to disable the code immediately without deleting it.',
                    'عطّله لإيقاف الكود فورًا بدون حذفه.'
                ),
            Forms\Components\DateTimePicker::make('starts_at')
                ->label(__('admin.fields.starts_at'))
                ->validationAttribute(__('admin.fields.starts_at'))
                ->rushHelp(
                    'Code becomes usable at this time. Empty = usable immediately.',
                    'يصبح الكود صالحًا من هذا الوقت. فارغ = صالح فورًا.'
                ),
            Forms\Components\DateTimePicker::make('expires_at')
                ->label(__('admin.fields.expires_at'))
                ->validationAttribute(__('admin.fields.expires_at'))
                ->rushHelp(
                    'Code stops working after this time. Empty = no expiry.',
                    'يتوقف الكود بعد هذا الوقت. فارغ = بلا انتهاء.'
                ),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->label(__('admin.fields.code'))->searchable()->sortable()->copyable(),
                Tables\Columns\TextColumn::make('type')->label(__('admin.fields.type'))->badge(),
                Tables\Columns\TextColumn::make('value')->label(__('admin.fields.value')),
                Tables\Columns\TextColumn::make('times_redeemed')->label(__('admin.fields.times_redeemed')),
                Tables\Columns\TextColumn::make('max_redemptions')->label(__('admin.fields.max_redemptions'))->placeholder('∞'),
                Tables\Columns\IconColumn::make('is_active')->label(__('admin.fields.is_active'))->boolean(),
                Tables\Columns\TextColumn::make('starts_at')->label(__('admin.fields.starts_at'))->dateTime()->toggleable(),
                Tables\Columns\TextColumn::make('expires_at')->label(__('admin.fields.expires_at'))->dateTime()->toggleable(),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')->label(__('admin.fields.is_active')),
                Tables\Filters\SelectFilter::make('type')
                    ->label(__('admin.fields.type'))
                    ->options(['fixed' => __('admin.values.fixed'), 'percent' => __('admin.values.percent')]),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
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
            'index' => Pages\ManagePromoCodes::route('/'),
        ];
    }
}
