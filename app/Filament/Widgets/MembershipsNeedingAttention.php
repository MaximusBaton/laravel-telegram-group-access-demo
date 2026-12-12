<?php

namespace App\Filament\Widgets;

use App\Access\AccessGrants;
use App\Access\MembershipQueries;
use App\Enums\GroupState;
use App\Jobs\RemoveFromGroup;
use App\Models\Membership;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * R11: removal failed. R12: in the group without valid access.
 */
class MembershipsNeedingAttention extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'People who need attention';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => MembershipQueries::needsAttention(Membership::query())->with('member', 'group'))
            ->defaultSort('updated_at', 'desc')
            ->paginated([10])
            ->emptyStateHeading('Nobody needs attention')
            ->columns([
                TextColumn::make('member')
                    ->state(fn (Membership $record): string => $record->member->displayName()),
                TextColumn::make('group.title'),
                TextColumn::make('problem')
                    ->badge()
                    ->color('danger')
                    ->state(fn (Membership $record): string => $record->group_state === GroupState::RemovalFailed ? 'Removal failed' : 'Not on the list'),
                TextColumn::make('details')
                    ->wrap()
                    ->state(fn (Membership $record): string => self::details($record)),
            ])
            ->recordActions([
                Action::make('remove')
                    ->label(fn (Membership $record): string => $record->group_state === GroupState::RemovalFailed ? 'Retry removal' : 'Remove from group')
                    ->color('danger')
                    ->hidden(fn (Membership $record): bool => $record->is_group_admin)
                    ->requiresConfirmation()
                    ->modalDescription('The bot removes this person from the group. They can come back with a code.')
                    ->action(function (Membership $record, AccessGrants $grants): void {
                        $grants->removeFromGroup($record);
                        Notification::make()->success()->title('Removal started')->body('The result appears here in a few seconds.')->send();
                    }),
            ]);
    }

    private static function details(Membership $membership): string
    {
        if ($membership->group_state !== GroupState::RemovalFailed) {
            return 'In the group without valid access. Remove them, or give access on the Members page.';
        }

        // Plain words for the group owner; Telegram's own answer is in the event log.
        $text = $membership->is_group_admin
            ? RemoveFromGroup::GROUP_ADMIN
            : ($membership->removal_error ?? 'The bot could not remove this person.');

        $retryAt = $membership->removal_retry_at;

        if ($retryAt !== null) {
            $text .= ' The bot tries again at '.$retryAt->format($retryAt->isToday() ? 'H:i' : 'j M, H:i').' UTC.';
        }

        return $text;
    }
}
