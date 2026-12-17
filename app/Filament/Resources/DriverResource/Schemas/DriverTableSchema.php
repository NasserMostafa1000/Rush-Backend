<?php

namespace App\Filament\Resources\DriverResource\Schemas;

use App\Business\Services\DriverService;
use App\Data\Models\DriverProfile;
use App\Data\Models\OsProvider;
use App\Data\Models\ServiceTransportation;
use App\Data\Models\User;
use App\Filament\Resources\DriverResource\Actions\AiDocumentCheckAction;
use App\Filament\Support\DriverAdminPresenter;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

final class DriverTableSchema
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('avatar')
                    ->label('')
                    ->circular()
                    ->defaultImageUrl(url('/images/driver-avatar-fallback.svg'))
                    ->getStateUsing(fn (User $record): ?string => DriverAdminPresenter::personalPhotoUrl($record))
                    ->size(42),
                Tables\Columns\TextColumn::make('id')->label(__('admin.fields.id'))->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('public_id')->hidden()->label(__('admin.fields.public_id'))->searchable()->copyable()->toggleable(),
                Tables\Columns\TextColumn::make('name')->label(__('admin.fields.name'))->searchable()->sortable()
                    ->description(fn (User $record): string => $record->phone ?: '—'),
                Tables\Columns\TextColumn::make('email')->label(__('admin.fields.email'))->searchable()->toggleable(),
                Tables\Columns\TextColumn::make('driverProfile.verification_status')
                    ->label(__('admin.fields.verification'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => filled($state)
                        ? __('admin.driver_status.'.$state)
                        : '—')
                    ->color(fn (?string $state): string => DriverAdminPresenter::statusBadgeColor($state)),
                Tables\Columns\TextColumn::make('rating_avg')
                    ->label(__('admin.fields.rating'))
                    ->state(fn (User $record): string => $record->rating_avg !== null
                        ? '★ '.number_format((float) $record->rating_avg, 1).' ('.(int) $record->rating_count.')'
                        : '—')
                    ->badge()
                    ->color(fn (User $record): string => match (true) {
                        $record->rating_avg === null => 'gray',
                        (float) $record->rating_avg < \App\Business\Support\DriverRatingPriority::threshold() => 'danger',
                        (float) $record->rating_avg < 4 => 'warning',
                        default => 'success',
                    })
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('rating_avg', $direction)),
                Tables\Columns\TextColumn::make('ai_decision')
                    ->label('AI')
                    ->visible(fn (): bool => (bool) config('rush.admin_ai_enabled'))
                    ->badge()
                    ->state(fn (User $record): ?string => $record->driverProfile?->ai_check['decision'] ?? null)
                    ->formatStateUsing(fn (?string $state): string => $state ? __('admin.ai_check.result_'.$state) : '—')
                    ->color(fn (?string $state): string => match ($state) {
                        'accept' => 'success', 'reject' => 'danger', 'review' => 'warning', default => 'gray',
                    })
                    ->toggleable(),
                Tables\Columns\IconColumn::make('driverProfile.is_online')
                    ->label(__('admin.fields.online'))
                    ->state(fn (User $record): bool => (bool) $record->driverProfile?->is_online && \App\Business\Support\DriverQueue::acceptsOffers($record))
                    ->boolean(),
                Tables\Columns\TextColumn::make('current_vehicle')
                    ->label(__('admin.fields.vehicle_type'))
                    ->state(function (User $record): string {
                        $code = DriverAdminPresenter::vehicleTypeCode($record);
                        if ($code) {
                            return __('admin.vehicle_types.'.$code);
                        }

                        return DriverAdminPresenter::vehicleTypeLabel($record);
                    }),
                Tables\Columns\TextColumn::make('vehicle_plate')
                    ->label(__('admin.fields.plate_number'))
                    ->state(fn (User $record): string => DriverAdminPresenter::plateNumber($record))
                    ->badge()
                    ->color('primary'),
                Tables\Columns\TextColumn::make('driverProfile.service_area')->label(__('admin.fields.area'))->toggleable(),
                Tables\Columns\TextColumn::make('last_login_at')->label(__('admin.fields.last_login_at'))->dateTime()->sortable()->toggleable(),
                Tables\Columns\TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('verification_status')
                    ->label(__('admin.fields.verification'))
                    ->options([
                        DriverProfile::STATUS_INCOMPLETE => __('admin.driver_status.incomplete'),
                        DriverProfile::STATUS_UNDER_REVIEW => __('admin.driver_status.under_review'),
                        DriverProfile::STATUS_APPROVED => __('admin.driver_status.approved'),
                        DriverProfile::STATUS_REJECTED => __('admin.driver_status.rejected'),
                        DriverProfile::STATUS_CHANGES_REQUESTED => __('admin.driver_status.changes_requested'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->whereHas(
                            'driverProfile',
                            fn (Builder $q) => $q->where('verification_status', $data['value']),
                        );
                    }),
                Tables\Filters\TernaryFilter::make('is_online')
                    ->label(__('admin.fields.online'))
                    ->queries(
                        // Online = takes offers: not on a Rush order and queue not full.
                        true: fn (Builder $query) => $query
                            ->whereHas('driverProfile', fn (Builder $q) => $q->where('is_online', true))
                            ->whereDoesntHave('activeDriverOrders', fn (Builder $o) => $o->whereHas('details', fn (Builder $d) => $d->where('delivery_speed_id', \App\Data\Models\DeliverySpeed::RUSH)))
                            ->has('activeDriverOrders', '<', \App\Business\Support\DriverQueue::max()),
                        false: fn (Builder $query) => $query->where(fn (Builder $q) => $q
                            ->whereHas('driverProfile', fn (Builder $p) => $p->where('is_online', false))
                            ->orWhereHas('activeDriverOrders', fn (Builder $o) => $o->whereHas('details', fn (Builder $d) => $d->where('delivery_speed_id', \App\Data\Models\DeliverySpeed::RUSH)))
                            ->orHas('activeDriverOrders', '>=', \App\Business\Support\DriverQueue::max())),
                    ),
                Tables\Filters\SelectFilter::make('vehicle_type')
                    ->label(__('admin.fields.vehicle_type'))
                    ->options([
                        ServiceTransportation::CAR => __('admin.values.car'),
                        ServiceTransportation::MOTORCYCLE => __('admin.values.motorcycle'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->whereHas('driverVehicles', function (Builder $q) use ($data) {
                            $q->where('is_current', true)
                                ->where('service_transportation_id', $data['value']);
                        });
                    }),
                Tables\Filters\SelectFilter::make('os_provider_id')
                    ->label(__('admin.fields.auth_provider'))
                    ->options([
                        OsProvider::GOOGLE => __('admin.values.google'),
                        OsProvider::APPLE => __('admin.values.apple'),
                        OsProvider::PHONE => __('admin.values.phone'),
                    ]),
                Tables\Filters\Filter::make('has_vehicle')
                    ->query(fn (Builder $query): Builder => $query->whereHas('driverVehicles')),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label(__('admin.actions.approve'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (User $record): bool => $record->driverProfile?->verification_status !== DriverProfile::STATUS_APPROVED)
                    ->requiresConfirmation()
                    ->action(function (User $record): void {
                        app(DriverService::class)->setVerificationStatus($record, DriverProfile::STATUS_APPROVED);
                        Notification::make()->title('Driver approved')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label(__('admin.actions.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->form([
                        Forms\Components\Textarea::make('note')->label(__('admin.fields.rejection_note'))->required(),
                    ])
                    ->action(function (User $record, array $data): void {
                        app(DriverService::class)->setVerificationStatus(
                            $record,
                            DriverProfile::STATUS_REJECTED,
                            $data['note'] ?? null,
                        );
                        Notification::make()->title('Driver rejected')->danger()->send();
                    }),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    AiDocumentCheckAction::bulk(),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }
}
