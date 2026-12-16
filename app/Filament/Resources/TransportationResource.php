<?php

namespace App\Filament\Resources;

use App\Data\Models\ServiceTransportation;
use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\TransportationResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class TransportationResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'transportations';
    }

    protected static function singularTranslationKey(): string
    {
        return 'transportation';
    }

    protected static function navigationGroupKey(): string
    {
        return 'catalog';
    }

    protected static ?string $model = ServiceTransportation::class;

    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('id')
                ->numeric()
                ->disabled()
                ->dehydrated(),
            Forms\Components\TextInput::make('code')
                ->disabled()
                ->dehydrated(false),
            Forms\Components\TextInput::make('label')
                ->required()
                ->maxLength(64),
            Forms\Components\TextInput::make('surcharge_price')
                ->label(__('admin.fields.surcharge_price'))
                ->numeric()
                ->required()
                ->minValue(0)
                ->helperText(fn () => app()->getLocale() === 'ar' ? 'تُضاف إلى رسوم التوصيل عند اختيار هذه المركبة.' : 'Added to the delivery fee when this vehicle is selected.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->sortable(),
                Tables\Columns\TextColumn::make('code'),
                Tables\Columns\TextColumn::make('label')->searchable(),
                Tables\Columns\TextColumn::make('surcharge_price')->money('AED'),
                Tables\Columns\TextColumn::make('updated_at')->dateTime()->toggleable(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->defaultSort('id');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageTransportations::route('/'),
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
