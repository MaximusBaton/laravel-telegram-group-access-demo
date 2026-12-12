<?php

namespace App\Filament\Resources\EventLogs\Tables;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Models\EventLog;
use App\Models\Member;
use App\Telegram\BotMessages;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class EventLogsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('member', 'group', 'user'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('When (UTC)')
                    ->dateTime('j M Y, H:i'),
                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (EventType $state): string => self::label($state->value))
                    ->color(fn (EventType $state): string => match ($state) {
                        EventType::RemovalFailed, EventType::BotRightsChanged, EventType::UnlistedMemberJoined => 'danger',
                        EventType::AccessGranted, EventType::AccessExtended, EventType::JoinApproved, EventType::MemberJoined => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('member')
                    ->state(fn (EventLog $record): ?string => $record->member?->displayName())
                    ->placeholder('—'),
                TextColumn::make('details')
                    ->state(fn (EventLog $record): ?string => self::details($record->data))
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('by')
                    ->state(fn (EventLog $record): string => match ($record->actor) {
                        Actor::Admin => 'Admin: '.($record->user->name ?? 'deleted user'),
                        Actor::Api => 'API',
                        Actor::Bot => 'Bot',
                    }),
                TextColumn::make('group.title')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('member')
                    ->relationship('member', 'first_name')
                    ->getOptionLabelFromRecordUsing(fn (Member $record): string => $record->displayName())
                    ->searchable(['first_name', 'last_name', 'username']),
                SelectFilter::make('type')
                    ->multiple()
                    ->options(collect(EventType::cases())->mapWithKeys(fn (EventType $type) => [$type->value => self::label($type->value)])->all()),
                Filter::make('date')
                    ->schema([
                        DatePicker::make('from')->label('From (UTC)'),
                        DatePicker::make('until')->label('Until (UTC)'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '>=', $date.' 00:00:00'))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '<=', $date.' 23:59:59')))
                    ->indicateUsing(fn (array $data): ?string => match (true) {
                        filled($data['from'] ?? null) && filled($data['until'] ?? null) => "{$data['from']} – {$data['until']} (UTC)",
                        filled($data['from'] ?? null) => "From {$data['from']} (UTC)",
                        filled($data['until'] ?? null) => "Until {$data['until']} (UTC)",
                        default => null,
                    }),
            ]);
    }

    private static function label(string $value): string
    {
        return ucfirst(str_replace('_', ' ', $value));
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    private static function details(?array $data): ?string
    {
        if ($data === null || $data === []) {
            return null;
        }

        return collect($data)
            ->map(fn (mixed $value, string $key): string => self::label($key).': '.self::value($value))
            ->implode(', ');
    }

    private static function value(mixed $value): string
    {
        // Times are stored as ISO 8601; shown the same way as everywhere else in the panel.
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value) === 1) {
            return BotMessages::date(Carbon::parse($value));
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }
}
