<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Business\Services\DriverService;
use App\Filament\Resources\DriverResource;
use Filament\Resources\Pages\CreateRecord;

class CreateDriver extends CreateRecord
{
    protected static string $resource = DriverResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return DriverResource::mutateFormDataBeforeCreate($data);
    }

    protected function afterCreate(): void
    {
        app(DriverService::class)->ensureProfile($this->record);
    }
}
