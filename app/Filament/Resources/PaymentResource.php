<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasTranslatedNavigation;

use App\Data\Models\Payment;
use App\Filament\Resources\PaymentResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class PaymentResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'payments';
    }

    protected static function singularTranslationKey(): string
    {
        return 'payment';
    }

    protected static function navigationGroupKey(): string
    {
        return 'finance';
    }

    protected static ?string $model = Payment::class;

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';


    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('public_id')->disabled()
                ->rushHelp('Public payment ID.', 'معرّف الدفع العام.'),
            Forms\Components\TextInput::make('order_id')->disabled()
                ->rushHelp('Related order.', 'الطلب المرتبط.'),
            Forms\Components\Select::make('user_id')->relationship('user', 'name')->disabled()
                ->rushHelp('Paying user.', 'المستخدم الدافع.'),
            Forms\Components\TextInput::make('provider')->disabled()
                ->rushHelp('Payment provider (e.g. stripe).', 'مزوّد الدفع (مثل stripe).'),
            Forms\Components\TextInput::make('method')->disabled()
                ->rushHelp('card / cash / etc.', 'بطاقة / كاش / إلخ.'),
            Forms\Components\TextInput::make('status')->disabled()
                ->rushHelp('paid, pending, refunded, …', 'مدفوع، معلّق، مسترد، …'),
            Forms\Components\TextInput::make('amount')->numeric()->disabled()
                ->rushHelp('Charged amount.', 'المبلغ المحصّل.'),
            Forms\Components\TextInput::make('currency')->disabled()
                ->rushHelp('Currency code (AED).', 'رمز العملة (AED).'),
            Forms\Components\TextInput::make('refunded_amount')->numeric()->disabled()
                ->rushHelp('Amount already refunded.', 'المبلغ الذي تم استرداده.'),
            Forms\Components\TextInput::make('stripe_payment_intent_id')->disabled()->columnSpanFull()
                ->rushHelp('Stripe PaymentIntent id.', 'معرّف PaymentIntent في Stripe.'),
            Forms\Components\TextInput::make('stripe_refund_id')->disabled()->columnSpanFull()
                ->rushHelp('Stripe refund id if any.', 'معرّف الاسترداد في Stripe إن وُجد.'),
            Forms\Components\DateTimePicker::make('paid_at')->disabled()
                ->rushHelp('When payment succeeded.', 'متى نجحت عملية الدفع.'),
            Forms\Components\DateTimePicker::make('refunded_at')->disabled()
                ->rushHelp('When refund completed.', 'متى اكتمل الاسترداد.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('public_id')->label(__('admin.fields.public_id'))->searchable()->copyable()->limit(16),
                Tables\Columns\TextColumn::make('order_id')->label(__('admin.fields.order_id'))->searchable()->limit(12),
                Tables\Columns\TextColumn::make('user.name')->label(__('admin.fields.user'))->searchable(),
                Tables\Columns\TextColumn::make('provider')->label(__('admin.fields.provider'))->badge(),
                Tables\Columns\TextColumn::make('method')->label(__('admin.fields.method')),
                Tables\Columns\TextColumn::make('status')->label(__('admin.fields.status'))->badge(),
                Tables\Columns\TextColumn::make('amount')->label(__('admin.fields.amount'))->money(fn (Payment $record) => strtoupper($record->currency ?? 'AED'))->sortable(),
                Tables\Columns\TextColumn::make('refunded_amount')->label(__('admin.fields.refunded_amount'))->money('AED')->toggleable(),
                Tables\Columns\TextColumn::make('paid_at')->label(__('admin.fields.paid_at'))->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label(__('admin.fields.status')),
                Tables\Filters\SelectFilter::make('provider')->label(__('admin.fields.provider')),
                Tables\Filters\SelectFilter::make('method')->label(__('admin.fields.method')),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManagePayments::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }
}
