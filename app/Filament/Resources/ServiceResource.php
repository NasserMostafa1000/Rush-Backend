<?php

namespace App\Filament\Resources;

use App\Data\Models\Service;

use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\ServiceResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class ServiceResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'services';
    }

    protected static function singularTranslationKey(): string
    {
        return 'service';
    }

    protected static function navigationGroupKey(): string
    {
        return 'catalog';
    }

    protected static ?string $model = Service::class;

    protected static ?string $navigationIcon = 'heroicon-o-squares-2x2';


    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('id')
                ->numeric()
                ->disabled()
                ->dehydrated()
                ->rushHelp('Fixed service ID used by the mobile apps.', 'معرّف الخدمة الثابت المستخدم في التطبيقات.'),
            Forms\Components\TextInput::make('service_name')
                ->label(__('admin.fields.service_name'))
                ->required()
                ->maxLength(120)
                ->validationAttribute(__('admin.fields.service_name'))
                ->rushHelp('Display name of the delivery service.', 'الاسم الظاهر لخدمة التوصيل.'),
            Forms\Components\TextInput::make('standard_price')
                ->label(__('admin.fields.standard_price'))
                ->numeric()
                ->required()
                ->minValue(0)
                ->validationAttribute(__('admin.fields.standard_price'))
                ->rushHelp('Price per km in AED when the customer picks a motorcycle.', 'سعر الكيلو بالدرهم عند اختيار دراجة نارية.'),
            Forms\Components\TextInput::make('car_price_per_km')
                ->label(__('admin.fields.car_price_per_km'))
                ->numeric()
                ->required()
                ->minValue(0)
                ->validationAttribute(__('admin.fields.car_price_per_km'))
                ->rushHelp('Price per km in AED when the customer picks a car.', 'سعر الكيلو بالدرهم عند اختيار سيارة.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->sortable(),
                Tables\Columns\TextColumn::make('service_name')->label(__('admin.fields.service_name'))->searchable(),
                Tables\Columns\TextColumn::make('standard_price')->label(__('admin.fields.standard_price'))->money('AED'),
                Tables\Columns\TextColumn::make('car_price_per_km')->label(__('admin.fields.car_price_per_km'))->money('AED'),
                Tables\Columns\TextColumn::make('updated_at')->label(__('admin.fields.updated_at'))->dateTime()->toggleable(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->defaultSort('id');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageServices::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }
}
