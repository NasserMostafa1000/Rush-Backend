<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Business\Services\DriverService;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Filament\Resources\DriverResource;
use App\Filament\Resources\DriverResource\Actions\AiDocumentCheckAction;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewDriver extends ViewRecord
{
    protected static string $resource = DriverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AiDocumentCheckAction::make(fn () => $this->refreshFormData(['driverProfile'])),
            Actions\Action::make('approve')
                ->label(__('admin.actions.approve'))
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->visible(fn (): bool => $this->driver()?->verification_status !== DriverProfile::STATUS_APPROVED)
                ->requiresConfirmation()
                ->action(function (): void {
                    /** @var User $record */
                    $record = $this->getRecord();
                    app(DriverService::class)->setVerificationStatus($record, DriverProfile::STATUS_APPROVED);
                    Notification::make()->title(__('admin.driver_changes.driver_approved'))->success()->send();
                    $this->refreshFormData(['driverProfile']);
                }),
            Actions\Action::make('reject')
                ->label(__('admin.actions.reject'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => $this->driver()?->verification_status !== DriverProfile::STATUS_REJECTED)
                ->form([
                    Forms\Components\Textarea::make('note')
                        ->label(__('admin.fields.rejection_note'))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    /** @var User $record */
                    $record = $this->getRecord();
                    app(DriverService::class)->setVerificationStatus(
                        $record,
                        DriverProfile::STATUS_REJECTED,
                        $data['note'] ?? null,
                    );
                    Notification::make()->title(__('admin.driver_changes.driver_rejected'))->danger()->send();
                    $this->refreshFormData(['driverProfile']);
                }),
            Actions\Action::make('approveChanges')
                ->label(__('admin.driver_changes.approve'))
                ->icon('heroicon-o-check')
                ->color('success')
                ->visible(fn (): bool => ! empty($this->driver()?->pending_changes))
                ->requiresConfirmation()
                ->modalDescription(__('admin.driver_changes.approve_help'))
                ->action(function (): void {
                    app(DriverService::class)->approvePendingChanges($this->getRecord());
                    Notification::make()->title(__('admin.driver_changes.approved'))->success()->send();
                    $this->refreshFormData(['driverProfile']);
                }),
            Actions\Action::make('rejectChanges')
                ->label(__('admin.driver_changes.reject'))
                ->icon('heroicon-o-x-mark')
                ->color('danger')
                ->visible(fn (): bool => ! empty($this->driver()?->pending_changes))
                ->form([
                    Forms\Components\Textarea::make('note')->label(__('admin.fields.rejection_note')),
                ])
                ->action(function (array $data): void {
                    app(DriverService::class)->rejectPendingChanges($this->getRecord(), $data['note'] ?? null);
                    Notification::make()->title(__('admin.driver_changes.rejected'))->send();
                    $this->refreshFormData(['driverProfile']);
                }),
            Actions\Action::make('requestChanges')
                ->label(__('admin.driver_changes.request'))
                ->icon('heroicon-o-pencil-square')
                ->color('warning')
                ->form([
                    Forms\Components\CheckboxList::make('fields')
                        ->label(__('admin.driver_changes.fields'))
                        ->options(collect(DriverService::REQUESTABLE_FIELDS)
                            ->mapWithKeys(fn (string $f) => [$f => __('admin.driver_changes.field.'.$f)])
                            ->all())
                        ->columns(2)
                        ->required(),
                    Forms\Components\Textarea::make('note')
                        ->label(__('admin.driver_changes.note'))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    app(DriverService::class)->requestChanges($this->getRecord(), $data['fields'] ?? [], (string) $data['note']);
                    Notification::make()->title(__('admin.driver_changes.requested'))->warning()->send();
                    $this->refreshFormData(['driverProfile']);
                }),
            Actions\EditAction::make(),
        ];
    }

    private function driver(): ?DriverProfile
    {
        /** @var User $record */
        $record = $this->getRecord();

        return $record->driverProfile;
    }
}
