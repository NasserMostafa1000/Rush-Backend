<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Business\Services\DriverService;
use App\Data\Models\DriverProfile;
use App\Data\Models\User;
use App\Data\Models\UserRole;
use App\Filament\Resources\DriverResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditDriver extends EditRecord
{
    protected static string $resource = DriverResource::class;

    private ?string $previousVerificationStatus = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['user_role_id'] = UserRole::DRIVER;

        /** @var User $record */
        $record = $this->getRecord();
        $this->previousVerificationStatus = $record->driverProfile?->verification_status;

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var User $record */
        $record = $this->getRecord()->fresh(['driverProfile']);
        $status = $record->driverProfile?->verification_status;
        if ($status === null || $status === $this->previousVerificationStatus) {
            return;
        }

        // Route status changes through DriverService so approval/rejection pushes fire.
        app(DriverService::class)->setVerificationStatus(
            $record,
            (string) $status,
            $record->driverProfile?->verification_note,
            $this->previousVerificationStatus,
        );
    }
}
