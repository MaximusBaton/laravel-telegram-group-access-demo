<?php

namespace App\Filament\Resources\AccessCodes\Tables;

use App\Access\AccessCodeGenerator;
use App\Filament\CurrentAdmin;
use App\Models\AccessCode;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AccessCodesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('last_four')
                    ->label('Code')
                    ->formatStateUsing(fn (string $state): string => '••••'.$state)
                    ->fontFamily('mono')
                    ->searchable(),
                TextColumn::make('plan.name'),
                TextColumn::make('uses')
                    ->state(fn (AccessCode $record): string => $record->used_count.' / '.$record->max_uses),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn (AccessCode $record): string => self::status($record))
                    ->color(fn (string $state): string => $state === 'Usable' ? 'success' : ($state === 'Revoked' ? 'danger' : 'gray')),
                TextColumn::make('expires_at')
                    ->label('Expires (UTC)')
                    ->dateTime('j M Y, H:i')
                    ->placeholder('Never'),
                TextColumn::make('external_id')
                    ->label('API grant')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label('Created (UTC)')
                    ->dateTime('j M Y, H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('plan')
                    ->relationship('plan', 'name'),
                SelectFilter::make('state')
                    ->label('Status')
                    ->options(['usable' => 'Usable', 'revoked' => 'Revoked'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'usable' => $query->whereNull('revoked_at')
                            ->whereColumn('used_count', '<', 'max_uses')
                            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                            ->whereHas('plan', fn (Builder $query) => $query->where('is_active', true)),
                        'revoked' => $query->whereNotNull('revoked_at'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->visible(fn (AccessCode $record): bool => $record->revoked_at === null)
                    ->requiresConfirmation()
                    ->modalHeading(fn (AccessCode $record): string => 'Revoke code ••••'.$record->last_four.'?')
                    ->modalDescription('The code stops working. Access already given with it stays.')
                    ->action(fn (AccessCode $record, AccessCodeGenerator $generator) => $generator->revoke($record, CurrentAdmin::get())),
            ]);
    }

    private static function status(AccessCode $code): string
    {
        return match (true) {
            $code->revoked_at !== null => 'Revoked',
            $code->used_count >= $code->max_uses => 'Used up',
            $code->expires_at !== null && $code->expires_at->isPast() => 'Expired',
            ! $code->plan->is_active => 'Plan disabled',
            default => 'Usable',
        };
    }
}
