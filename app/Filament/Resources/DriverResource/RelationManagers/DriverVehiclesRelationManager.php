<?php

namespace App\Filament\Resources\DriverResource\RelationManagers;

use App\Data\Models\ServiceTransportation;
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
                        ServiceTransportation::CAR => 'Car',
                        ServiceTransportation::MOTORCYCLE => 'Motorcycle',
                    ])
                    ->required()
                    ->rushHelp(
                        'Must match the order transportation type to receive offers.',
                        'يجب أن يطابق نوع مركبة الطلب لاستقبال العروض.'
                    ),
                Forms\Components\TextInput::make('model')
                    ->label(__('admin.fields.model'))
                    ->required()
                    ->maxLength(120)
                    ->rushHelp('Vehicle model name.', 'موديل المركبة.'),
                Forms\Components\TextInput::make('color')
                    ->label(__('admin.fields.color'))
                    ->maxLength(64)
                    ->rushHelp('Vehicle color.', 'لون المركبة.'),
                Forms\Components\TextInput::make('plate_number')
                    ->label(__('admin.fields.plate_number'))
                    ->required()
                    ->maxLength(32)
                    ->rushHelp('License plate number.', 'رقم اللوحة.'),
                Forms\Components\Toggle::make('is_current')
                    ->label(__('admin.fields.current_vehicle'))
                    ->rushHelp(
                        'The active vehicle used for matching new order offers.',
                        'المركبة النشطة المستخدمة لمطابقة عروض الطلبات الجديدة.'
                    ),
                Forms\Components\TextInput::make('vehicle_image_path')
                    ->label(__('admin.fields.vehicle_image_path'))
                    ->columnSpanFull()
                    ->rushHelp('R2 path for vehicle photo.', 'مسار R2 لصورة المركبة.'),
                Forms\Components\TextInput::make('document_path')
                    ->label(__('admin.fields.document_path'))
                    ->columnSpanFull()
                    ->rushHelp('R2 path for vehicle registration document.', 'مسار R2 لوثيقة تسجيل المركبة.'),
            ])
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('plate_number')
            ->columns([
                Tables\Columns\IconColumn::make('is_current')->boolean()->label(__('admin.fields.current')),
                Tables\Columns\TextColumn::make('transportation.label')->label(__('admin.fields.type'))->badge(),
                Tables\Columns\TextColumn::make('model')->label(__('admin.fields.model'))->searchable(),
                Tables\Columns\TextColumn::make('color')->label(__('admin.fields.color')),
                Tables\Columns\TextColumn::make('plate_number')->label(__('admin.fields.plate_number'))->searchable(),
                Tables\Columns\TextColumn::make('vehicle_image_path')->label(__('admin.fields.vehicle_image_path'))->limit(20)->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('document_path')->label(__('admin.fields.document_path'))->limit(20)->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('service_transportation_id')
                    ->label(__('admin.fields.type'))
                    ->options([
                        ServiceTransportation::CAR => 'Car',
                        ServiceTransportation::MOTORCYCLE => 'Motorcycle',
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
