<?php

namespace App\Telegram\Handlers;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;

/**
 * The bot's own status changed: in a private chat (blocked or unblocked) or in a group (rights).
 */
final class MyChatMemberHandler
{
    /**
     * @param  array<mixed>  $update
     */
    public function handle(array $update): void
    {
        $chatId = data_get($update, 'chat.id');
        $status = data_get($update, 'new_chat_member.status');

        if (! is_int($chatId) || ! is_string($status)) {
            return;
        }

        if (data_get($update, 'chat.type') === 'private') {
            $this->privateChat($update, $status);
        } else {
            $this->group($update, $chatId, $status);
        }
    }

    /**
     * @param  array<mixed>  $update
     */
    private function privateChat(array $update, string $status): void
    {
        $from = $update['from'] ?? null;

        if (! is_array($from)) {
            return;
        }

        $member = Member::fromTelegram($from);
        $canMessage = $status !== 'kicked';

        if ($member->can_message === $canMessage) {
            return;
        }

        $member->update(['can_message' => $canMessage]);

        if (! $canMessage) {
            EventLog::record(EventType::BotBlocked, Actor::Bot, member: $member);
        }
    }

    /**
     * R10: rights taken away or the bot removed: the admin panel shows what to give back.
     *
     * @param  array<mixed>  $update
     */
    private function group(array $update, int $chatId, string $status): void
    {
        $group = Group::query()->where('chat_id', $chatId)->first();

        if ($group === null) {
            return;
        }

        $isAdmin = $status === 'administrator';
        $group->update([
            'bot_status' => $status,
            'can_invite_users' => $isAdmin && data_get($update, 'new_chat_member.can_invite_users') === true,
            'can_restrict_members' => $isAdmin && data_get($update, 'new_chat_member.can_restrict_members') === true,
            // Links the bot created stop working without its admin rights.
            'invite_link' => $isAdmin ? $group->invite_link : null,
            'rights_checked_at' => now(),
        ]);

        EventLog::record(EventType::BotRightsChanged, Actor::Bot, group: $group, data: [
            'status' => $status,
            'missing' => $group->missingRights(),
        ]);
    }
}
