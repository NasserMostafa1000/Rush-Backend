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
                    Notification::make()->title('Driver approved')->success()->send();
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
                    Notification::make()->title('Driver rejected')->danger()->send();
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
