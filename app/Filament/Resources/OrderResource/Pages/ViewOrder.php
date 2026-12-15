<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Resources\OrderResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('receipt')
                ->label(__('receipt.title'))
                ->icon('heroicon-o-document-text')
                ->url(fn (): string => \App\Business\Services\ReceiptService::signedUrl($this->record->id, app()->getLocale()))
                ->openUrlInNewTab(),
            Actions\EditAction::make(),
        ];
    }
}
