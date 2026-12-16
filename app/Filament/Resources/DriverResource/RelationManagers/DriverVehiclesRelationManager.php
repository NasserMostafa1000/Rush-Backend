<?php

namespace App\Filament\Resources\DriverResource\RelationManagers;

use App\Data\Models\DriverVehicle;
use App\Data\Models\ServiceTransportation;
use App\Filament\Support\DriverAdminPresenter;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class DriverVehiclesRelationManager extends RelationManager
{
    protected static string $relationship = 'driverVehicles';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.sections.vehicles');
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('service_transportation_id')
                    ->label(__('admin.fields.vehicle_type'))
                    ->options([
                        ServiceTransportation::CAR => __('admin.values.car'),
                        ServiceTransportation::MOTORCYCLE => __('admin.values.motorcycle'),
                    ])
                    ->required()
                    ->rushHelp(
                        'Must match the order transportation type to receive offers.',
                        'يجب أن يطابق نوع مركبة الطلب لاستقبال العروض.'
                    ),
                Forms\Components\TextInput::make('model')
                    ->label(__('admin.fields.model'))
                    ->required()
                    ->maxLength(120),
                Forms\Components\TextInput::make('color')
                    ->label(__('admin.fields.color'))
                    ->maxLength(64),
                Forms\Components\TextInput::make('plate_number')
                    ->label(__('admin.fields.plate_number'))
                    ->required()
                    ->maxLength(32),
                Forms\Components\Toggle::make('is_current')
                    ->label(__('admin.fields.current_vehicle')),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('plate_number')
            ->columns([
                Tables\Columns\ImageColumn::make('vehicle_preview')
                    ->label('')
                    ->square()
                    ->size(48)
                    ->getStateUsing(
                        fn (DriverVehicle $record): ?string => DriverAdminPresenter::url($record->vehicle_image_path),
                    ),
                Tables\Columns\IconColumn::make('is_current')->boolean()->label(__('admin.fields.current')),
                Tables\Columns\TextColumn::make('transportation.label')->label(__('admin.fields.type'))->badge(),
                Tables\Columns\TextColumn::make('model')->label(__('admin.fields.model'))->searchable(),
                Tables\Columns\TextColumn::make('color')->label(__('admin.fields.color')),
                Tables\Columns\TextColumn::make('plate_number')->label(__('admin.fields.plate_number'))->searchable()->badge()->color('primary'),
                Tables\Columns\ImageColumn::make('document_preview')
                    ->label(__('admin.fields.document_path'))
                    ->square()
                    ->size(48)
                    ->getStateUsing(
                        fn (DriverVehicle $record): ?string => DriverAdminPresenter::url($record->document_path),
                    ),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('service_transportation_id')
                    ->label(__('admin.fields.type'))
                    ->options([
                        ServiceTransportation::CAR => __('admin.values.car'),
                        ServiceTransportation::MOTORCYCLE => __('admin.values.motorcycle'),
                    ]),
                Tables\Filters\TernaryFilter::make('is_current')->label(__('admin.fields.current')),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }
}
