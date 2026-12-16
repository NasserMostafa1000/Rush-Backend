<?php

namespace App\Filament\Resources;

use App\Business\Services\CodSettlementService;

use App\Data\Models\Order;
use App\Data\Models\OrderStatus;
use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Resources\OrderResource\RelationManagers;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrderResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'orders';
    }

    protected static function singularTranslationKey(): string
    {
        return 'order';
    }

    protected static function navigationGroupKey(): string
    {
        return 'operations';
    }

    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';


    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'id';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make(__('admin.sections.order'))
                    ->schema([
                        Forms\Components\TextInput::make('id')
                            ->disabled()
                            ->rushHelp('Public order ID (RSH-…).', 'معرّف الطلب العام (RSH-…).'),
                        Forms\Components\Select::make('user_id')
                            ->relationship('user', 'name')
                            ->searchable()
                            ->preload()
                            ->rushHelp('Customer who placed the order.', 'العميل الذي أنشأ الطلب.'),
                        Forms\Components\Select::make('driver_id')
                            ->relationship('driver', 'name')
                            ->searchable()
                            ->preload()
                            ->rushHelp('Assigned driver (empty while awaiting).', 'السائق المعيّن (فارغ أثناء الانتظار).'),
                        Forms\Components\Select::make('service_id')
                            ->relationship('service', 'service_name')
                            ->rushHelp('Delivery service type.', 'نوع خدمة التوصيل.'),
                        Forms\Components\Select::make('status_id')
                            ->label(__('admin.fields.status'))
                            ->options(fn () => OrderStatus::query()->pluck('label', 'id')->all())
                            ->required()
                            ->rushHelp('Current lifecycle status of the order.', 'الحالة الحالية لدورة حياة الطلب.'),
                        Forms\Components\Select::make('payment_method')
                            ->options([
                                'cash' => __('admin.values.cash'),
                                'card' => __('admin.values.card'),
                                'stripe' => __('admin.values.stripe'),
                            ])
                            ->rushHelp('How the customer pays.', 'طريقة دفع العميل.'),
                        Forms\Components\Select::make('payer')
                            ->options(['sender' => __('admin.values.sender'), 'receiver' => __('admin.values.receiver')])
                            ->rushHelp('Who pays: sender or receiver.', 'من يدفع: المرسل أو المستلم.'),
                        Forms\Components\Select::make('pickup_timing')
                            ->options(['asap' => __('admin.values.asap'), 'scheduled' => __('admin.values.scheduled')])
                            ->rushHelp('asap or scheduled.', 'فوري (asap) أو مجدول (scheduled).'),
                        Forms\Components\DateTimePicker::make('scheduled_pickup_at')
                            ->rushHelp('Pickup time when scheduled.', 'وقت الاستلام إذا كان مجدولًا.'),
                        Forms\Components\DateTimePicker::make('ordered_at')
                            ->rushHelp('When the order was created.', 'متى تم إنشاء الطلب.'),
                        Forms\Components\DateTimePicker::make('picked_up_at')
                            ->rushHelp('When the driver marked picked up.', 'متى علّم السائق أنه استلم.'),
                        Forms\Components\DateTimePicker::make('delivered_at')
                            ->rushHelp('When the order was delivered.', 'متى تم التسليم.'),
                        Forms\Components\DateTimePicker::make('cancelled_at')
                            ->rushHelp('When the order was cancelled.', 'متى أُلغي الطلب.'),
                        Forms\Components\Textarea::make('cancellation_reason')
                            ->columnSpanFull()
                            ->rushHelp('Why the order was cancelled.', 'سبب إلغاء الطلب.'),
                    ])
                    ->columns(2),
                Forms\Components\Section::make(__('admin.sections.money'))
                    ->schema([
                        Forms\Components\TextInput::make('subtotal')
                            ->numeric()
                            ->rushHelp('Amount before discounts/tips.', 'المبلغ قبل الخصومات والإكرامية.'),
                        Forms\Components\TextInput::make('discount_amount')
                            ->numeric()
                            ->rushHelp('Promo code discount in AED.', 'خصم كود البرومو بالدرهم.'),
                        Forms\Components\TextInput::make('loyalty_discount_amount')
                            ->numeric()
                            ->rushHelp('Discount from redeemed loyalty points.', 'خصم نقاط الولاء المستبدلة.'),
                        Forms\Components\TextInput::make('loyalty_points_redeemed')
                            ->numeric()
                            ->rushHelp('Loyalty points spent on this order.', 'نقاط الولاء المصروفة على هذا الطلب.'),
                        Forms\Components\TextInput::make('tip_amount')
                            ->numeric()
                            ->rushHelp('Customer tip for the driver.', 'إكرامية العميل للسائق.'),
                        Forms\Components\TextInput::make('total')
                            ->numeric()
                            ->rushHelp('Final amount charged/collected.', 'المبلغ النهائي المحصّل.'),
                        Forms\Components\TextInput::make('per_km_rate')
                            ->numeric()
                            ->rushHelp('Service per-km rate snapshotted on the order.', 'سعر الكيلومتر المثبت على الطلب.'),
                        Forms\Components\TextInput::make('distance_fee')
                            ->numeric()
                            ->rushHelp('Distance × per-km fee.', 'رسوم المسافة × سعر الكم.'),
                        Forms\Components\TextInput::make('vehicle_fee')->hidden()
                            ->numeric()
                            ->rushHelp('Vehicle surcharge.', 'رسوم المركبة الإضافية.'),
                        Forms\Components\TextInput::make('app_commission')
                            ->numeric()
                            ->rushHelp('Flat app commission (AED 5 default).', 'عمولة التطبيق الثابتة (5 درهم افتراضياً).'),
                        Forms\Components\TextInput::make('location_change_km')
                            ->numeric()
                            ->rushHelp('Extra km from dropoff changes.', 'كيلومترات إضافية من تغيير موقع التسليم.'),
                        Forms\Components\TextInput::make('location_change_fee')
                            ->numeric()
                            ->rushHelp('Fee from dropoff location changes.', 'رسوم تغيير موقع التسليم.'),
                        Forms\Components\TextInput::make('return_distance_km')
                            ->numeric()
                            ->rushHelp('Return trip km when driver cancels at dropoff.', 'كم الإرجاع عند إلغاء السائق عند التسليم.'),
                        Forms\Components\TextInput::make('return_distance_fee')
                            ->numeric()
                            ->rushHelp('Return distance fee portion.', 'جزء رسوم مسافة الإرجاع.'),
                        Forms\Components\TextInput::make('cancellation_fee_total')
                            ->numeric()
                            ->rushHelp('Total driver-cancel return fee (distance + commission).', 'إجمالي رسوم إلغاء السائق (مسافة + عمولة).'),
                        Forms\Components\TextInput::make('driver_earning_amount')
                            ->numeric()
                            ->rushHelp('Driver pay snapshotted at delivery.', 'أجر السائق المثبت عند التسليم.'),
                        Forms\Components\TextInput::make('cash_to_collect')
                            ->numeric()
                            ->rushHelp('Cash the driver should collect (COD).', 'الكاش المطلوب تحصيله من السائق (COD).'),
                        Forms\Components\Select::make('cash_settlement_status')
                            ->options([
                                'pending' => __('admin.values.pending'),
                                'settled' => __('admin.values.settled'),
                                'not_applicable' => 'N/A',
                            ])
                            ->rushHelp('Whether COD cash was settled with the platform.', 'هل تم تسوية كاش COD مع المنصة.'),
                        Forms\Components\DateTimePicker::make('cash_settled_at')
                            ->rushHelp('When COD was marked settled.', 'متى تم تعليم تسوية الكاش.'),
                        Forms\Components\Select::make('refund_status')
                            ->options([
                                'none' => __('admin.values.none'),
                                'pending' => __('admin.values.pending'),
                                'refunded' => __('admin.values.refunded'),
                            ])
                            ->rushHelp('Card refund status if cancelled.', 'حالة استرداد البطاقة عند الإلغاء.'),
                        Forms\Components\TextInput::make('distance_km')
                            ->numeric()
                            ->rushHelp('Estimated trip distance in km.', 'مسافة الرحلة التقديرية بالكم.'),
                        Forms\Components\TextInput::make('offer_search_radius_m')->hidden()
                            ->numeric()
                            ->rushHelp('Current driver offer search radius in meters.', 'نصف قطر البحث الحالي عن السائقين بالأمتار.'),
                        Forms\Components\DateTimePicker::make('dropoff_wait_started_at')
                            ->rushHelp('When the driver arrived at dropoff (wait-to-cancel clock).', 'متى وصل السائق للتسليم (بداية انتظار الإلغاء).'),
                        Forms\Components\Select::make('cancelled_by')
                            ->options(['customer' => __('admin.values.customer'), 'driver' => __('admin.values.driver'), 'system' => __('admin.values.system'), 'admin' => __('admin.values.admin')])
                            ->rushHelp('Who cancelled: customer, driver, or system.', 'من ألغى: عميل أو سائق أو النظام.'),
                        Forms\Components\TextInput::make('rating')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(5)
                            ->rushHelp('Customer rating 1–5.', 'تقييم العميل من 1 إلى 5.'),
                        Forms\Components\Textarea::make('rating_comment')
                            ->columnSpanFull()
                            ->rushHelp('Optional rating comment.', 'تعليق التقييم الاختياري.'),
                        Forms\Components\Textarea::make('pricing_breakdown')->hidden()
                            ->formatStateUsing(fn ($state) => is_array($state) ? json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : $state)
                            ->rows(8)
                            ->columnSpanFull()
                            ->rushHelp('Structured fee lines JSON.', 'بنود الرسوم بصيغة JSON.'),
                        Forms\Components\TextInput::make('delivery_proof_path')->hidden()
                            ->columnSpanFull()
                            ->rushHelp('R2 path of delivery proof image.', 'مسار R2 لصورة إثبات التسليم.'),
                    ])
                    ->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->searchable()->copyable()->sortable(),
                Tables\Columns\TextColumn::make('user.name')->label(__('admin.fields.customer'))->searchable()->sortable(),
                Tables\Columns\TextColumn::make('driver.name')->label(__('admin.fields.driver'))->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('service.service_name')->label(__('admin.fields.service'))->toggleable(),
                Tables\Columns\TextColumn::make('status.label')
                    ->label(__('admin.fields.status'))
                    ->badge()
                    ->color(fn (?string $state): string => match (strtolower((string) $state)) {
                        'delivered' => 'success',
                        'cancelled' => 'danger',
                        'awaiting driver', 'awaiting_driver' => 'warning',
                        default => 'info',
                    }),
                Tables\Columns\TextColumn::make('payment_method')->label(__('admin.fields.payment_method'))->badge()->toggleable(),
                Tables\Columns\TextColumn::make('total')->label(__('admin.fields.total'))->money('AED')->sortable(),
                Tables\Columns\TextColumn::make('tip_amount')->label(__('admin.fields.tip_amount'))->money('AED')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('driver_earning_amount')->label(__('admin.fields.driver_earning'))->money('AED')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('cash_to_collect')->label(__('admin.fields.cash_to_collect'))->money('AED')->toggleable(),
                Tables\Columns\TextColumn::make('cash_settlement_status')->label(__('admin.fields.cash_settlement_status'))->badge()->toggleable(),
                Tables\Columns\TextColumn::make('rating')->label(__('admin.fields.rating'))->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('ordered_at')->label(__('admin.fields.ordered_at'))->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('delivered_at')->label(__('admin.fields.delivered_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status_id')
                    ->label(__('admin.fields.status'))
                    ->options(fn () => OrderStatus::query()->pluck('label', 'id')->all()),
                Tables\Filters\SelectFilter::make('payment_method')
                    ->label(__('admin.fields.payment_method'))
                    ->options([
                        'cash' => __('admin.values.cash'),
                        'card' => __('admin.values.card'),
                        'stripe' => __('admin.values.stripe'),
                    ]),
                Tables\Filters\SelectFilter::make('service_id')
                    ->label(__('admin.fields.service'))
                    ->relationship('service', 'service_name'),
                Tables\Filters\SelectFilter::make('cash_settlement_status')
                    ->label(__('admin.fields.cash_settlement_status'))
                    ->options([
                        'pending' => __('admin.values.pending'),
                        'settled' => __('admin.values.settled'),
                        'not_applicable' => 'N/A',
                    ]),
                Tables\Filters\Filter::make('has_driver')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('driver_id')),
                Tables\Filters\Filter::make('cod_pending')
                    ->label(__('admin.fields.cod_pending'))
                    ->query(fn (Builder $query): Builder => $query
                        ->where('payment_method', 'cash')
                        ->where('cash_settlement_status', 'pending')
                        ->where('cash_to_collect', '>', 0)),
            ])
            ->actions([
                Tables\Actions\Action::make('settleCod')
                    ->label(__('admin.actions.settle_cod'))
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (Order $record): bool => $record->payment_method === 'cash'
                        && $record->cash_settlement_status === 'pending'
                        && (float) $record->cash_to_collect > 0)
                    ->requiresConfirmation()
                    ->action(function (Order $record): void {
                        app(CodSettlementService::class)->settle($record->id, auth()->user());
                        Notification::make()->title('COD settled')->success()->send();
                    }),
                Tables\Actions\Action::make('receipt')
                    ->label(__('receipt.title'))
                    ->icon('heroicon-o-document-text')
                    ->url(fn (Order $record): string => \App\Business\Services\ReceiptService::signedUrl($record->id, app()->getLocale()))
                    ->openUrlInNewTab(),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->defaultSort('ordered_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\DetailsRelationManager::class,
            RelationManagers\PaymentsRelationManager::class,
            RelationManagers\StatusEventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view' => Pages\ViewOrder::route('/{record}'),
            'edit' => Pages\EditOrder::route('/{record}/edit'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
