<?php

namespace App\Filament\Resources\Members\Tables;

use App\Access\AccessGrants;
use App\Access\AccessMessages;
use App\Access\Delivery;
use App\Access\ErasureBlocked;
use App\Access\MemberMessenger;
use App\Access\MembershipQueries;
use App\Access\PersonalDataEraser;
use App\Access\RedeemOutcome;
use App\Enums\Actor;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Filament\CurrentAdmin;
use App\Filament\Resources\EventLogs\EventLogResource;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Telegram\BotMessages;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MembersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('latestMembership.group'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->state(fn (Member $record): string => $record->displayName())
                    ->description(fn (Member $record): ?string => $record->username !== null ? '@'.$record->username : null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $query) use ($search) {
                        $query->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('username', 'like', '%'.ltrim($search, '@').'%');

                        if (ctype_digit($search)) {
                            $query->orWhere('telegram_id', (int) $search);
                        }
                    })),
                TextColumn::make('telegram_id')
                    ->label('Telegram ID')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('access')
                    ->badge()
                    ->state(fn (Member $record): string => self::access($record->latestMembership))
                    ->color(fn (string $state): string => match ($state) {
                        'Active' => 'success',
                        'Revoked' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('ends_at')
                    ->label('Ends (UTC)')
                    ->state(fn (Member $record): ?string => self::endsAt($record->latestMembership))
                    ->placeholder('—'),
                TextColumn::make('group_state')
                    ->label('In the group')
                    ->state(fn (Member $record): ?string => match ($record->latestMembership?->group_state) {
                        GroupState::InGroup => 'In the group',
                        GroupState::Left => 'Left',
                        GroupState::NotJoined => 'Not joined',
                        GroupState::RemovalFailed => 'Still in: removal failed',
                        null => null,
                    })
                    ->description(fn (Member $record): ?string => $record->latestMembership?->is_group_admin ? 'Group admin' : null)
                    ->placeholder('—'),
                TextColumn::make('attention')
                    ->label('Needs attention')
                    ->badge()
                    ->color('danger')
                    ->state(fn (Member $record): ?string => self::attention($record->latestMembership))
                    ->tooltip(fn (Member $record): ?string => $record->latestMembership?->removal_error),
            ])
            ->filters([
                SelectFilter::make('access')
                    ->options(['active' => 'Active', 'expired' => 'Expired', 'revoked' => 'Revoked', 'none' => 'No access'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'active' => $query->whereHas('latestMembership', fn (Builder $query) => MembershipQueries::active($query)),
                        'expired' => $query->whereHas('latestMembership', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                            ->where('status', MembershipStatus::Expired)
                            ->orWhere(fn (Builder $query) => $query->where('status', MembershipStatus::Active)->where('ends_at', '<=', now())))),
                        'revoked' => $query->whereHas('latestMembership', fn (Builder $query) => $query->where('status', MembershipStatus::Revoked)),
                        'none' => $query->where(fn (Builder $query) => $query
                            ->doesntHave('latestMembership')
                            ->orWhereHas('latestMembership', fn (Builder $query) => $query->where('status', MembershipStatus::None))),
                        default => $query,
                    }),
                Filter::make('expiring')
                    ->label('Ends within 7 days')
                    ->query(fn (Builder $query): Builder => $query->whereHas('latestMembership', fn (Builder $query) => MembershipQueries::endingWithinDays($query, 7))),
                Filter::make('attention')
                    ->label('Needs attention')
                    ->query(fn (Builder $query): Builder => $query->whereHas('latestMembership', fn (Builder $query) => MembershipQueries::needsAttention($query))),
            ])
            ->recordActions([
                ActionGroup::make([
                    self::extendAction(),
                    self::revokeAction(),
                    self::removeAction(),
                    Action::make('events')
                        ->label('Event log')
                        ->icon('heroicon-o-clock')
                        ->url(fn (Member $record): string => EventLogResource::getUrl('index', ['filters' => ['member' => ['value' => $record->id]]])),
                    self::eraseAction(),
                ]),
            ]);
    }

    private static function extendAction(): Action
    {
        return Action::make('extend')
            ->label('Give or extend access')
            ->icon('heroicon-o-plus-circle')
            ->hidden(fn (Member $record): bool => $record->erased_at !== null)
            ->modalDescription('Active access is extended from its end date; otherwise it starts now. Lifetime access is never shortened. The bot tells the person.')
            ->schema(fn (Member $record): array => [
                Select::make('group_id')
                    ->label('Group')
                    ->options(fn () => Group::query()->orderBy('title')->pluck('title', 'id'))
                    ->default($record->latestMembership->group_id ?? Group::query()->value('id'))
                    ->required(),
                Toggle::make('lifetime')
                    ->live(),
                TextInput::make('days')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(3650)
                    ->default(30)
                    ->required(fn (Get $get): bool => ! $get('lifetime'))
                    ->hidden(fn (Get $get): bool => (bool) $get('lifetime')),
            ])
            ->action(function (Member $record, array $data, AccessGrants $grants, AccessMessages $messages, MemberMessenger $messenger): void {
                $group = Group::query()->findOrFail((int) $data['group_id']);
                $days = ($data['lifetime'] ?? false) ? null : (int) $data['days'];
                $result = $grants->grantByAdmin($record, $group, $days, CurrentAdmin::get());

                if ($result->outcome === RedeemOutcome::AlreadyLifetime || $result->membership === null) {
                    Notification::make()->warning()->title('This person already has lifetime access')->send();

                    return;
                }

                // Access is saved first: a message that does not arrive changes nothing.
                [$text, $replyMarkup] = $messages->granted($result->membership, $result->outcome);
                self::notify(match ($result->outcome) {
                    RedeemOutcome::Extended => 'Access extended',
                    RedeemOutcome::MadeLifetime => 'Access made lifetime',
                    default => 'Access given',
                }, $messenger->sendNow($record, $text, $replyMarkup));
            });
    }

    private static function revokeAction(): Action
    {
        return Action::make('revoke')
            ->label('Revoke access')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->visible(fn (Member $record): bool => $record->latestMembership?->isActive() === true)
            ->requiresConfirmation()
            ->modalDescription('Access ends now and the bot removes this person from the group and tells them. They can come back with a new code.')
            ->action(function (Member $record, AccessGrants $grants, MemberMessenger $messenger): void {
                $membership = $record->latestMembership;

                if ($membership === null || ! $grants->revoke($membership, Actor::Admin, CurrentAdmin::get(), message: false)) {
                    Notification::make()->warning()->title('This access had already ended')->send();

                    return;
                }

                self::notify('Access revoked', $messenger->sendNow($record, BotMessages::accessRevoked($membership->group)));
            });
    }

    private static function notify(string $title, Delivery $delivery): void
    {
        match ($delivery) {
            Delivery::Sent => Notification::make()->success()->title($title)->body('The bot told them.')->send(),
            Delivery::Later => Notification::make()->success()->title($title)
                ->body('Telegram is not responding right now, so the bot will send the message later.')->send(),
            Delivery::NotDelivered => Notification::make()->warning()->title($title)
                ->body("The bot's message did not reach this person: they blocked the bot or never started it. The details are in the event log.")
                ->persistent()->send(),
        };
    }

    private static function removeAction(): Action
    {
        return Action::make('removeFromGroup')
            ->label(fn (Member $record): string => $record->latestMembership?->group_state === GroupState::RemovalFailed ? 'Retry removal' : 'Remove from group')
            ->icon('heroicon-o-arrow-right-start-on-rectangle')
            ->color('danger')
            ->visible(fn (Member $record): bool => self::canBeRemoved($record->latestMembership))
            ->requiresConfirmation()
            ->modalDescription('This person has no valid access. The bot removes them from the group; they can come back with a code.')
            ->action(function (Member $record, AccessGrants $grants): void {
                $membership = $record->latestMembership;

                if ($membership !== null) {
                    $grants->removeFromGroup($membership);
                }

                Notification::make()->success()->title('Removal started')->body('The result appears here in a few seconds.')->send();
            });
    }

    private static function eraseAction(): Action
    {
        return Action::make('erase')
            ->label('Erase personal data')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->hidden(fn (Member $record): bool => $record->erased_at !== null)
            ->requiresConfirmation()
            ->modalHeading('Erase personal data?')
            ->modalDescription('Active access is revoked and the person is removed from the group. Then their Telegram ID, name, username and stored messages are deleted. The access history stays without them. This cannot be undone.')
            ->modalSubmitActionLabel('Erase')
            ->action(function (Member $record, PersonalDataEraser $eraser): void {
                try {
                    $eraser->erase($record, CurrentAdmin::get());
                } catch (ErasureBlocked $e) {
                    Notification::make()->danger()->title('Nothing was erased')->body($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('Personal data erased')->send();
            });
    }

    private static function access(?Membership $membership): string
    {
        return match (true) {
            $membership === null || $membership->status === MembershipStatus::None => 'No access',
            $membership->isActive() => 'Active',
            $membership->status === MembershipStatus::Revoked => 'Revoked',
            default => 'Expired',
        };
    }

    private static function endsAt(?Membership $membership): ?string
    {
        if ($membership === null || $membership->status === MembershipStatus::None) {
            return null;
        }

        return $membership->ends_at?->format('j M Y, H:i') ?? 'Lifetime';
    }

    private static function attention(?Membership $membership): ?string
    {
        return match (true) {
            $membership === null => null,
            $membership->group_state === GroupState::RemovalFailed => 'Removal failed',
            $membership->isNotOnTheList() => 'Not on the list',
            default => null,
        };
    }

    private static function canBeRemoved(?Membership $membership): bool
    {
        return $membership !== null
            && ! $membership->isActive()
            && ! $membership->is_group_admin
            && in_array($membership->group_state, [GroupState::InGroup, GroupState::RemovalFailed], true);
    }
}
