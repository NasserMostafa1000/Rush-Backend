<?php

namespace App\Filament\Support;

use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** "Export to Excel" header action: streams the filtered table as UTF-8 CSV. */
final class CsvExport
{
    /**
     * @param  callable(): Builder  $query
     * @param  array<string, callable(mixed): mixed>  $columns  label => value getter
     */
    public static function action(string $file, callable $query, array $columns): Action
    {
        return Action::make('exportCsv')
            ->label(__('admin.reports.export'))
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->action(function () use ($file, $query, $columns): StreamedResponse {
                return response()->streamDownload(function () use ($query, $columns) {
                    $out = fopen('php://output', 'w');
                    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel shows Arabic correctly.
                    fputcsv($out, array_keys($columns));
                    $query()->chunk(500, function ($rows) use ($out, $columns) {
                        foreach ($rows as $row) {
                            fputcsv($out, array_map(fn ($get) => $get($row), array_values($columns)));
                        }
                    });
                    fclose($out);
                }, $file.'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            });
    }
}
