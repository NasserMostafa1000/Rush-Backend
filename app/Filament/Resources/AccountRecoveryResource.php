<?php

namespace App\Filament\Resources;

use App\Business\Exceptions\ApiException;
use App\Filament\Support\DriverAdminPresenter;
use App\Business\Services\AccountService;
use App\Data\Models\AccountRecoveryRequest;
use App\Data\Models\DriverProfile;
use App\Filament\Concerns\HasTranslatedNavigation;
use App\Filament\Resources\AccountRecoveryResource\Pages;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/** Drivers who lost their number and ask to move the account to a new one. */
class AccountRecoveryResource extends Resource
{
    use HasTranslatedNavigation;

    protected static ?string $model = AccountRecoveryRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-key';

    protected static ?int $navigationSort = 6;

    protected static function translationKey(): string
    {
        return 'recoveries';
    }

    protected static function singularTranslationKey(): string
    {
        return 'recovery';
    }

    protected static function navigationGroupKey(): string
    {
        return 'people';
    }

    public static function getNavigationBadge(): ?string
    {
        $n = AccountRecoveryRequest::query()->where('status', 'pending')->count();

        return $n > 0 ? (string) $n : null;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    private static function methodLabel(string $m): string
    {
        return __('admin.recovery.method_'.$m);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $url = fn (?string $p) => DriverAdminPresenter::url($p);
        $profile = fn (AccountRecoveryRequest $r) => DriverProfile::query()->where('user_id', $r->user_id)->first();

        return $infolist->schema([
            Infolists\Components\Section::make(__('admin.recovery.request'))->columns(3)->schema([
                Infolists\Components\TextEntry::make('user.name')->label(__('admin.fields.driver')),
                Infolists\Components\TextEntry::make('method')->label(__('admin.recovery.method'))
                    ->formatStateUsing(fn (string $state) => self::methodLabel($state))->badge(),
                Infolists\Components\IconEntry::make('evidence_verified')->label(__('admin.recovery.verified'))->boolean(),
                Infolists\Components\TextEntry::make('old_phone')->label(__('admin.recovery.old_phone')),
                Infolists\Components\TextEntry::make('new_phone')->label(__('admin.recovery.new_phone'))->weight('bold'),
                Infolists\Components\TextEntry::make('contact_email')->label(__('admin.fields.email'))->placeholder('—'),
                Infolists\Components\TextEntry::make('emirates_id')->label(__('admin.recovery.emirates_id_sent'))->placeholder('—'),
                Infolists\Components\TextEntry::make('profile_id')->label(__('admin.recovery.emirates_id_on_file'))
                    ->state(fn (AccountRecoveryRequest $r) => $profile($r)?->national_id_number ?: '—'),
                Infolists\Components\TextEntry::make('created_at')->label(__('admin.fields.created_at'))->dateTime(),
            ]),
            Infolists\Components\Section::make(__('admin.recovery.compare'))
                ->description(__('admin.recovery.compare_hint'))
                ->visible(fn (AccountRecoveryRequest $r) => $r->method === 'identity')
                ->columns(2)->schema([
                    Infolists\Components\ImageEntry::make('selfie')->label(__('admin.recovery.selfie_new'))
                        ->state(fn (AccountRecoveryRequest $r) => $url($r->selfie_path))->height(260),
                    Infolists\Components\ImageEntry::make('photo_on_file')->label(__('admin.recovery.photo_on_file'))
                        ->state(fn (AccountRecoveryRequest $r) => $url($profile($r)?->personal_photo_path))->height(260),
                    Infolists\Components\ImageEntry::make('id_new')->label(__('admin.recovery.id_new'))
                        ->state(fn (AccountRecoveryRequest $r) => $url($r->id_front_path))->height(220),
                    Infolists\Components\ImageEntry::make('id_on_file')->label(__('admin.recovery.id_on_file'))
                        ->state(fn (AccountRecoveryRequest $r) => $url($profile($r)?->national_id_front_path))->height(220),
                ]),
            Infolists\Components\Section::make(__('admin.recovery.decision'))->columns(3)->schema([
                Infolists\Components\TextEntry::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn (string $state) => __('admin.values.'.$state)),
                Infolists\Components\TextEntry::make('reviewer.name')->label(__('admin.recovery.reviewed_by'))->placeholder('—'),
                Infolists\Components\TextEntry::make('reviewed_at')->label(__('admin.recovery.reviewed_at'))->dateTime()->placeholder('—'),
                Infolists\Components\TextEntry::make('admin_note')->label(__('admin.fields.admin_note'))->placeholder('—')->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('user.name')->label(__('admin.fields.driver'))->searchable(),
                Tables\Columns\TextColumn::make('old_phone')->label(__('admin.recovery.old_phone'))->searchable(),
                Tables\Columns\TextColumn::make('new_phone')->label(__('admin.recovery.new_phone'))->searchable(),
                Tables\Columns\TextColumn::make('method')->label(__('admin.recovery.method'))->badge()
                    ->formatStateUsing(fn (string $state) => self::methodLabel($state)),
                Tables\Columns\IconColumn::make('evidence_verified')->label(__('admin.recovery.verified'))->boolean(),
                Tables\Columns\TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn (string $state) => __('admin.values.'.$state))
                    ->color(fn (string $state) => match ($state) {
                        'pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger', default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label(__('admin.fields.status'))->options([
                    'pending' => __('admin.values.pending'),
                    'approved' => __('admin.values.approved'),
                    'rejected' => __('admin.values.rejected'),
                ])->default('pending'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('approve')
                    ->label(__('admin.actions.approve'))->color('success')->icon('heroicon-o-check')
                    ->visible(fn (AccountRecoveryRequest $r) => $r->status === 'pending')
                    ->requiresConfirmation()
                    ->modalDescription(fn (AccountRecoveryRequest $r) => __('admin.recovery.approve_confirm', ['phone' => $r->new_phone]))
                    ->form([Forms\Components\Textarea::make('note')->label(__('admin.fields.admin_note'))->rows(2)])
                    ->action(function (AccountRecoveryRequest $r, array $data) {
                        try {
                            app(AccountService::class)->approveRecovery($r, Auth::user(), $data['note'] ?? null);
                            Notification::make()->title(__('admin.recovery.approved_done'))->success()->send();
                        } catch (ApiException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('reject')
                    ->label(__('admin.actions.reject'))->color('danger')->icon('heroicon-o-x-mark')
                    ->visible(fn (AccountRecoveryRequest $r) => $r->status === 'pending')
                    ->form([Forms\Components\Textarea::make('note')->label(__('admin.recovery.reject_reason'))->required()->rows(3)])
                    ->action(function (AccountRecoveryRequest $r, array $data) {
                        app(AccountService::class)->rejectRecovery($r, Auth::user(), $data['note']);
                        Notification::make()->title(__('admin.recovery.rejected_done'))->success()->send();
                    }),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageAccountRecoveries::route('/')];
    }
}
