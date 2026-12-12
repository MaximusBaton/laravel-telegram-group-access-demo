<?php

namespace App\Filament\Resources\Plans\Tables;

use App\Models\Plan;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                // The API takes this ID as "plan".
                TextColumn::make('id')
                    ->label('ID'),
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('group.title'),
                TextColumn::make('duration_days')
                    ->label('Duration')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? 'Lifetime' : $state.' days')
                    ->placeholder('Lifetime'),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                TextColumn::make('access_codes_count')
                    ->label('Codes')
                    ->counts('accessCodes'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('disable')
                    ->label('Disable')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (Plan $record): bool => $record->is_active)
                    ->requiresConfirmation()
                    ->modalDescription('Unused codes of this plan stop working. Access people already have stays until its end date.')
                    ->action(fn (Plan $record) => $record->update(['is_active' => false])),
                Action::make('enable')
                    ->label('Enable')
                    ->icon('heroicon-o-check')
                    ->visible(fn (Plan $record): bool => ! $record->is_active)
                    ->action(fn (Plan $record) => $record->update(['is_active' => true])),
            ]);
    }
}
