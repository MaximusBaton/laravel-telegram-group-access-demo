<?php

namespace App\Filament\Resources\Groups\Tables;

use App\Access\GroupConnector;
use App\Models\Group;
use App\Telegram\Exceptions\TelegramException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class GroupsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->searchable(),
                TextColumn::make('chat_id')
                    ->label('Chat ID'),
                TextColumn::make('rights')
                    ->label('Bot rights')
                    ->badge()
                    ->state(fn (Group $record): string => $record->missingRights() === [] ? 'OK' : 'Missing: '.implode(', ', $record->missingRights()))
                    ->color(fn (Group $record): string => $record->missingRights() === [] ? 'success' : 'danger'),
                TextColumn::make('rights_checked_at')
                    ->label('Checked (UTC)')
                    ->dateTime('j M Y, H:i')
                    ->placeholder('Never'),
                TextColumn::make('memberships_count')
                    ->label('People')
                    ->counts('memberships'),
            ])
            ->recordActions([
                Action::make('checkRights')
                    ->label('Check rights')
                    ->icon('heroicon-o-arrow-path')
                    ->action(function (Group $record, GroupConnector $connector): void {
                        try {
                            $connector->checkRights($record);
                        } catch (TelegramException $e) {
                            Notification::make()->danger()->title('Telegram did not answer')->body($e->description)->send();

                            return;
                        }

                        $missing = $record->missingRights();
                        Notification::make()
                            ->title($missing === [] ? 'The bot has all the rights it needs' : 'The bot needs: '.implode(', ', $missing))
                            ->color($missing === [] ? 'success' : 'warning')
                            ->send();
                    }),
            ]);
    }
}
