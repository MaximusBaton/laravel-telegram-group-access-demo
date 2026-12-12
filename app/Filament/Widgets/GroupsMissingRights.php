<?php

namespace App\Filament\Widgets;

use App\Access\GroupConnector;
use App\Models\Group;
use App\Telegram\Exceptions\TelegramException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * R10: without these rights the bot cannot let people in or remove them.
 */
class GroupsMissingRights extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Groups where the bot lacks rights';

    public static function canView(): bool
    {
        return Group::query()->get()->contains(fn (Group $group) => $group->missingRights() !== []);
    }

    public function table(Table $table): Table
    {
        $ids = Group::query()->get()->filter(fn (Group $group) => $group->missingRights() !== [])->modelKeys();

        return $table
            ->query(fn () => Group::query()->whereKey($ids))
            ->paginated(false)
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('missing')
                    ->label('Give the bot')
                    ->state(fn (Group $record): string => implode(', ', array_map(fn (string $right) => match ($right) {
                        'administrator' => 'admin status',
                        'can_invite_users' => 'Invite users via link',
                        'can_restrict_members' => 'Ban users',
                        default => $right,
                    }, $record->missingRights()))),
                TextColumn::make('rights_checked_at')
                    ->label('Checked (UTC)')
                    ->dateTime('j M Y, H:i')
                    ->placeholder('Never'),
            ])
            ->recordActions([
                Action::make('checkRights')
                    ->label('Check again')
                    ->action(function (Group $record, GroupConnector $connector): void {
                        try {
                            $connector->checkRights($record);
                        } catch (TelegramException $e) {
                            Notification::make()->danger()->title('Telegram did not answer')->body($e->description)->send();

                            return;
                        }

                        Notification::make()->title($record->missingRights() === [] ? 'All rights are in place' : 'Rights are still missing')->send();
                    }),
            ]);
    }
}
