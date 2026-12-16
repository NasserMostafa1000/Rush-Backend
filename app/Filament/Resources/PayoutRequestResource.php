<?php

namespace App\Filament\Resources;

use App\Business\Services\DriverWalletService;

use App\Data\Models\DriverPayoutRequest;
use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\PayoutRequestResource\Pages;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class PayoutRequestResource extends Resource
{
    use HasTranslatedNavigation;

    protected static function translationKey(): string
    {
        return 'payouts';
    }

    protected static function singularTranslationKey(): string
    {
        return 'payout';
    }

    protected static function navigationGroupKey(): string
    {
        return 'finance';
    }

    protected static ?string $model = DriverPayoutRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-currency-dollar';



    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('id')->disabled()
                ->rushHelp('Payout request ID.', 'معرّف طلب السحب.'),
            Forms\Components\Select::make('user_id')
                ->relationship('user', 'name')
                ->disabled()
                ->rushHelp('Driver requesting the payout.', 'السائق طالب السحب.'),
            Forms\Components\TextInput::make('amount')->numeric()->disabled()
                ->rushHelp('Requested payout amount in AED.', 'مبلغ السحب المطلوب بالدرهم.'),
            Forms\Components\TextInput::make('method')->disabled()
                ->rushHelp('Preferred payout method (bank / ziina / …).', 'طريقة السحب المفضّلة (بنك / زيينة / …).'),
            Forms\Components\Select::make('status')
                ->options([
                    DriverPayoutRequest::STATUS_PENDING => __('admin.values.pending'),
                    DriverPayoutRequest::STATUS_APPROVED => __('admin.values.approved'),
                    DriverPayoutRequest::STATUS_REJECTED => __('admin.values.rejected'),
                    DriverPayoutRequest::STATUS_PAID => __('admin.values.paid'),
                ])
                ->required()
                ->rushHelp(
                    'Admin decision: pending → approved/rejected/paid.',
                    'قرار الأدمن: معلّق ← موافق / مرفوض / مدفوع.'
                ),
            Forms\Components\Textarea::make('admin_note')->rows(3)->columnSpanFull()
                ->rushHelp('Note shown when rejecting or processing.', 'ملاحظة عند الرفض أو المعالجة.'),
            Forms\Components\DateTimePicker::make('processed_at')->disabled()
                ->rushHelp('When the request was processed.', 'متى تمت معالجة الطلب.'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->limit(12)->copyable(),
                Tables\Columns\TextColumn::make('user.name')->label(__('admin.fields.driver'))->searchable(),
                Tables\Columns\TextColumn::make('user.phone')->label(__('admin.fields.phone'))->toggleable(),
                Tables\Columns\TextColumn::make('amount')->label(__('admin.fields.amount'))->money('AED')->sortable(),
                Tables\Columns\TextColumn::make('method')->label(__('admin.fields.method'))->badge(),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('admin.fields.status'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        DriverPayoutRequest::STATUS_PENDING => 'warning',
                        DriverPayoutRequest::STATUS_APPROVED => 'info',
                        DriverPayoutRequest::STATUS_PAID => 'success',
                        DriverPayoutRequest::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('admin_note')->label(__('admin.fields.admin_note'))->limit(30)->toggleable(),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('processed_at')->label(__('admin.fields.processed_at'))->dateTime()->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->options([
                        DriverPayoutRequest::STATUS_PENDING => __('admin.values.pending'),
                        DriverPayoutRequest::STATUS_APPROVED => __('admin.values.approved'),
                        DriverPayoutRequest::STATUS_REJECTED => __('admin.values.rejected'),
                        DriverPayoutRequest::STATUS_PAID => __('admin.values.paid'),
                    ]),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label(__('admin.actions.approve'))
                    ->color('info')
                    ->visible(fn (DriverPayoutRequest $record): bool => $record->status === DriverPayoutRequest::STATUS_PENDING)
                    ->requiresConfirmation()
                    ->action(function (DriverPayoutRequest $record): void {
                        app(DriverWalletService::class)->processPayout($record->id, [
                            'status' => DriverPayoutRequest::STATUS_APPROVED,
                        ]);
                        Notification::make()->title('Payout approved')->success()->send();
                    }),
                Tables\Actions\Action::make('markPaid')
                    ->label(__('admin.actions.mark_paid'))
                    ->color('success')
                    ->visible(fn (DriverPayoutRequest $record): bool => in_array($record->status, [
                        DriverPayoutRequest::STATUS_PENDING,
                        DriverPayoutRequest::STATUS_APPROVED,
                    ], true))
                    ->requiresConfirmation()
                    ->action(function (DriverPayoutRequest $record): void {
                        app(DriverWalletService::class)->processPayout($record->id, [
                            'status' => DriverPayoutRequest::STATUS_PAID,
                        ]);
                        Notification::make()->title('Payout marked paid')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->color('danger')
                    ->visible(fn (DriverPayoutRequest $record): bool => $record->status === DriverPayoutRequest::STATUS_PENDING)
                    ->form([
                        Forms\Components\Textarea::make('admin_note')->required(),
                    ])
                    ->action(function (DriverPayoutRequest $record, array $data): void {
                        app(DriverWalletService::class)->processPayout($record->id, [
                            'status' => DriverPayoutRequest::STATUS_REJECTED,
                            'admin_note' => $data['admin_note'] ?? null,
                        ]);
                        Notification::make()->title('Payout rejected')->danger()->send();
                    }),
                Tables\Actions\ViewAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManagePayoutRequests::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }
}
