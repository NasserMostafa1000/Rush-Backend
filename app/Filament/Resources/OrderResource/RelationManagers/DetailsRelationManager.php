<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use App\Data\Models\OrderDetail;
use App\Filament\Support\UploadPreview;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class DetailsRelationManager extends RelationManager
{
    protected static string $relationship = 'details';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.sections.order_details');
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('store_name')
                ->rushHelp('Store name (personal shopping / multi-stop).', 'اسم المتجر (تسوق شخصي / توقفات متعددة).'),
            Forms\Components\Textarea::make('shopping_request')->rows(2)
                ->rushHelp('What the customer wants bought.', 'ما يطلب العميل شراءه.'),
            Forms\Components\TextInput::make('pickup_address')->columnSpanFull()
                ->rushHelp('Pickup address text.', 'نص عنوان الاستلام.'),
            Forms\Components\TextInput::make('dropoff_address')->columnSpanFull()
                ->rushHelp('Dropoff address text.', 'نص عنوان التسليم.'),
            Forms\Components\TextInput::make('sender_name')
                ->rushHelp('Sender contact name.', 'اسم المرسل.'),
            Forms\Components\TextInput::make('sender_phone')
                ->rushHelp('Sender phone.', 'هاتف المرسل.'),
            Forms\Components\TextInput::make('receiver_name')
                ->rushHelp('Receiver contact name.', 'اسم المستلم.'),
            Forms\Components\TextInput::make('receiver_phone')
                ->rushHelp('Receiver phone.', 'هاتف المستلم.'),
            Forms\Components\Textarea::make('inside_the_package')->rows(2)->columnSpanFull()
                ->rushHelp('Package contents description.', 'وصف محتويات الطرد.'),
            Forms\Components\TextInput::make('package_size')
                ->rushHelp('Package size category.', 'فئة حجم الطرد.'),
            Forms\Components\TextInput::make('expected_order_value')->numeric()
                ->rushHelp('Expected shopping cart value (AED).', 'قيمة المشتريات المتوقعة بالدرهم.'),
            Forms\Components\Toggle::make('is_already_paid')
                ->rushHelp('Whether the store purchase is already paid.', 'هل تم دفع فاتورة المتجر مسبقًا.'),
            Forms\Components\Placeholder::make('invoice_preview')
                ->label(__('admin.fields.invoice'))
                ->columnSpanFull()
                ->content(fn (?OrderDetail $record) => UploadPreview::html($record?->invoice_image_path, __('admin.fields.invoice'), __('admin.no_file'))),
            Forms\Components\TextInput::make('pickup_latitude')->hidden()->numeric()
                ->rushHelp('Pickup GPS latitude.', 'خط عرض الاستلام.'),
            Forms\Components\TextInput::make('pickup_longitude')->hidden()->numeric()
                ->rushHelp('Pickup GPS longitude.', 'خط طول الاستلام.'),
            Forms\Components\TextInput::make('dropoff_latitude')->hidden()->numeric()
                ->rushHelp('Dropoff GPS latitude.', 'خط عرض التسليم.'),
            Forms\Components\TextInput::make('dropoff_longitude')->hidden()->numeric()
                ->rushHelp('Dropoff GPS longitude.', 'خط طول التسليم.'),
            Forms\Components\Textarea::make('pickup_notes')->rows(2)
                ->rushHelp('Notes for pickup.', 'ملاحظات الاستلام.'),
            Forms\Components\Textarea::make('dropoff_notes')->rows(2)
                ->rushHelp('Notes for dropoff.', 'ملاحظات التسليم.'),
        ])->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->limit(10)->toggleable(),
                Tables\Columns\TextColumn::make('store_name')->label(__('admin.fields.store_name'))->searchable(),
                Tables\Columns\ImageColumn::make('invoice_image_path')
                    ->label(__('admin.fields.invoice'))
                    ->getStateUsing(fn (OrderDetail $record): ?string => UploadPreview::url($record->invoice_image_path))
                    ->url(fn (OrderDetail $record): ?string => UploadPreview::url($record->invoice_image_path), shouldOpenInNewTab: true)
                    ->toggleable(),
                Tables\Columns\TextColumn::make('transportation.label')->label(__('admin.fields.vehicle'))->badge(),
                Tables\Columns\TextColumn::make('deliverySpeed.label')->label(__('admin.fields.speed'))->toggleable(),
                Tables\Columns\TextColumn::make('deliveryPreference.label')->label(__('admin.fields.preference'))->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('pickup_address')->label(__('admin.fields.pickup_address'))->limit(30)->wrap(),
                Tables\Columns\TextColumn::make('dropoff_address')->label(__('admin.fields.dropoff_address'))->limit(30)->wrap(),
                Tables\Columns\TextColumn::make('sender_name')->label(__('admin.fields.sender_name'))->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('receiver_name')->label(__('admin.fields.receiver_name'))->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('picked_up_at')->label(__('admin.fields.picked_up_at'))->dateTime()->placeholder('—'),
                Tables\Columns\TextColumn::make('delivered_at')->label(__('admin.fields.delivered_at'))->dateTime()->placeholder('—'),
                Tables\Columns\ImageColumn::make('delivery_proof_path')
                    ->label(__('admin.fields.delivery_proof'))
                    ->getStateUsing(fn (OrderDetail $record): ?string => UploadPreview::url($record->delivery_proof_path))
                    ->url(fn (OrderDetail $record): ?string => UploadPreview::url($record->delivery_proof_path), shouldOpenInNewTab: true)
                    ->toggleable(),
                Tables\Columns\TextColumn::make('package_size')->label(__('admin.fields.package_size'))->toggleable(),
                Tables\Columns\TextColumn::make('expected_order_value')->label(__('admin.fields.expected_order_value'))->money('AED')->toggleable(),
                Tables\Columns\IconColumn::make('is_already_paid')->label(__('admin.fields.is_already_paid'))->boolean()->toggleable(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ]);
    }
}
