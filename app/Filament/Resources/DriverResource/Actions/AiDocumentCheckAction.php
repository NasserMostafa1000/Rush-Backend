<?php

namespace App\Filament\Resources\DriverResource\Actions;

use App\Business\Exceptions\ApiException;
use App\Business\Services\Dindex\DriverDocumentCheck;
use App\Data\Models\User;
use App\Jobs\CheckDriverDocumentsJob;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\BulkAction;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

/** "Check documents with AI" (D-INDEX): one driver now, or many in the background. */
final class AiDocumentCheckAction
{
    public static function make(callable $after): Action
    {
        return Action::make('ai_check')
            ->label(__('admin.ai_check.action'))
            ->icon('heroicon-o-sparkles')
            ->color('info')
            ->visible(fn (): bool => config('rush.admin_ai_enabled') && filled(config('dindex.api_key')))
            ->modalDescription(__('admin.ai_check.help'))
            ->form([self::applyToggle()])
            ->action(function (array $data, $record) use ($after): void {
                @set_time_limit(240);
                try {
                    $verdict = app(DriverDocumentCheck::class)->run($record, (bool) ($data['apply'] ?? false));
                    $decision = (string) ($verdict['decision'] ?? 'review');
                    $note = Notification::make()
                        ->title(__('admin.ai_check.result_'.$decision))
                        ->body(implode("\n", array_slice((array) ($verdict['reasons'] ?? []), 0, 4)));
                    ($decision === 'accept' ? $note->success() : ($decision === 'reject' ? $note->danger() : $note->warning()))->send();
                } catch (ApiException $e) {
                    Notification::make()->title(__('admin.ai_check.failed'))->body($e->getMessage())->danger()->send();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->title(__('admin.ai_check.failed'))->danger()->send();
                }
                $after();
            });
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('ai_check_bulk')
            ->label(__('admin.ai_check.bulk'))
            ->icon('heroicon-o-sparkles')
            ->color('info')
            ->visible(fn (): bool => config('rush.admin_ai_enabled') && filled(config('dindex.api_key')))
            ->modalDescription(__('admin.ai_check.bulk_help'))
            ->form([self::applyToggle()])
            ->action(function (Collection $records, array $data): void {
                $records->each(fn (User $driver) => CheckDriverDocumentsJob::dispatch((int) $driver->id, (bool) ($data['apply'] ?? false)));
                Notification::make()->title(__('admin.ai_check.queued', ['count' => $records->count()]))->success()->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function applyToggle(): Forms\Components\Toggle
    {
        return Forms\Components\Toggle::make('apply')
            ->label(__('admin.ai_check.apply'))
            ->helperText(__('admin.ai_check.apply_help'))
            ->default(false);
    }
}
