<?php

namespace App\Filament\Resources\EventLogs;

use App\Filament\Resources\EventLogs\Pages\ListEventLogs;
use App\Filament\Resources\EventLogs\Tables\EventLogsTable;
use App\Models\EventLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class EventLogResource extends Resource
{
    protected static ?string $model = EventLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $navigationLabel = 'Event log';

    protected static ?string $modelLabel = 'event';

    protected static ?string $pluralModelLabel = 'event log';

    protected static ?int $navigationSort = 5;

    public static function canCreate(): bool
    {
        return false;
    }

    // Sentence case, like the menu: Filament would say "Event Log".
    public static function getBreadcrumb(): string
    {
        return 'Event log';
    }

    public static function table(Table $table): Table
    {
        return EventLogsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEventLogs::route('/'),
        ];
    }
}
