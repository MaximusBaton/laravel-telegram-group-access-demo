<?php

namespace App\Telegram\Handlers;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;

/**
 * Someone joined or left the group, by any route.
 */
final class ChatMemberHandler
{
    /**
     * @param  array<mixed>  $update
     */
    public function handle(array $update): void
    {
        $chatId = data_get($update, 'chat.id');
        $user = data_get($update, 'new_chat_member.user');
        $status = data_get($update, 'new_chat_member.status');

        if (! is_int($chatId) || ! is_array($user) || ! is_string($status) || ($user['is_bot'] ?? false) === true) {
            return;
        }

        $group = Group::query()->where('chat_id', $chatId)->first();

        if ($group === null) {
            return;
        }

        $inChat = in_array($status, ['creator', 'administrator', 'member'], true)
            || ($status === 'restricted' && data_get($update, 'new_chat_member.is_member') === true);

        if (! $inChat) {
            // Only people the bot already knows. This also keeps an erased person from being
            // recreated by the "left" update that follows their removal.
            $membership = Membership::query()
                ->where('group_id', $group->id)
                ->whereHas('member', fn ($query) => $query->where('telegram_id', $user['id'] ?? null))
                ->first();

            if ($membership !== null) {
                $this->left($membership);
            }

            return;
        }

        $member = Member::fromTelegram($user);
        $membership = Membership::query()->where('member_id', $member->id)->where('group_id', $group->id)->first();
        $this->joined($member, $group, $membership, in_array($status, ['creator', 'administrator'], true));
    }

    private function joined(Member $member, Group $group, ?Membership $membership, bool $isAdmin): void
    {
        if ($membership === null && $isAdmin) {
            // The owner and admins are not managed by the bot, so there is nothing to record.
            return;
        }

        if ($membership === null) {
            // R12: added by an admin or another way around the bot. Not removed automatically.
            $membership = Membership::query()->create([
                'member_id' => $member->id,
                'group_id' => $group->id,
                'status' => MembershipStatus::None,
                'group_state' => GroupState::InGroup,
            ]);
            EventLog::record(EventType::UnlistedMemberJoined, Actor::Bot, $membership);

            return;
        }

        $wasInGroup = $membership->group_state === GroupState::InGroup;
        $membership->update(['group_state' => GroupState::InGroup, 'is_group_admin' => $isAdmin]);

        if ($wasInGroup) {
            return;
        }

        $membership->update(['removal_error' => null, 'removal_retry_at' => null]);
        EventLog::record($membership->isNotOnTheList() ? EventType::UnlistedMemberJoined : EventType::MemberJoined, Actor::Bot, $membership);
    }

    private function left(Membership $membership): void
    {
        if (! in_array($membership->group_state, [GroupState::InGroup, GroupState::RemovalFailed], true)) {
            return;
        }

        // R13: leaving does not end access; the person can come back until it runs out.
        $membership->update(['group_state' => GroupState::Left, 'is_group_admin' => false, 'removal_error' => null, 'removal_retry_at' => null]);
        EventLog::record(EventType::MemberLeft, Actor::Bot, $membership);
    }
}
