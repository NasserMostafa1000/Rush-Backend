<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class StatusEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'statusEvents';

    public static function getTitle(\Illuminate\Database\Eloquent\Model $ownerRecord, string $pageClass): string
    {
        return __('admin.sections.status_timeline');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('status.label')->label(__('admin.fields.status'))->badge(),
                Tables\Columns\TextColumn::make('note')->label(__('admin.fields.note'))->wrap(),
                Tables\Columns\TextColumn::make('occurred_at')->label(__('admin.fields.occurred_at'))->dateTime()->sortable(),
            ])
            ->defaultSort('occurred_at')
            ->actions([])
            ->headerActions([]);
    }
}
