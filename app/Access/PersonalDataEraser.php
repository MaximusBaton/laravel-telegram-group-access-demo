<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\EventLog;
use App\Models\Member;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use Illuminate\Support\Facades\DB;

/**
 * Erases what the bot knows about a person: Telegram ID, names and the updates they sent.
 * The access history stays, without anything that identifies them.
 */
final class PersonalDataEraser
{
    public function __construct(private readonly BotApi $bot) {}

    public function erase(Member $member, User $admin): void
    {
        $telegramId = $member->telegram_id;

        if ($telegramId === null) {
            return;
        }

        // Access ends and the person leaves the group first, while their Telegram ID is still known.
        foreach ($member->memberships()->with('group')->get() as $membership) {
            $inGroup = in_array($membership->group_state, [GroupState::InGroup, GroupState::RemovalFailed], true);

            if ($inGroup && $membership->is_group_admin) {
                throw new ErasureBlocked("This person is an admin of {$membership->group->title}. Remove their admin rights in Telegram first.");
            }

            if ($membership->isActive()) {
                $membership->update(['status' => MembershipStatus::Revoked]);
                EventLog::record(EventType::AccessRevoked, Actor::Admin, $membership, user: $admin);
            }

            if ($inGroup) {
                try {
                    $this->bot->unbanChatMember($membership->group->chat_id, $telegramId);
                } catch (TelegramException $e) {
                    throw new ErasureBlocked("Could not remove this person from {$membership->group->title}: {$e->description}. Nothing was erased; try again.");
                }

                $membership->update(['group_state' => GroupState::Left, 'removal_error' => null, 'removal_retry_at' => null]);
                EventLog::record(EventType::MemberRemoved, Actor::Admin, $membership, user: $admin);
            }
        }

        DB::transaction(function () use ($member, $telegramId, $admin) {
            TelegramUpdate::query()->where('from_id', $telegramId)->orWhere('subject_id', $telegramId)->delete();

            $member->update([
                'telegram_id' => null,
                'first_name' => null,
                'last_name' => null,
                'username' => null,
                'can_message' => false,
                'erased_at' => now(),
            ]);

            EventLog::record(EventType::PersonalDataErased, Actor::Admin, member: $member, user: $admin);
        });
    }
}
