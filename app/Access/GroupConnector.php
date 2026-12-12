<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\User;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use Illuminate\Support\Facades\DB;

/**
 * Connects a Telegram group and checks the bot's rights in it.
 */
final class GroupConnector
{
    public function __construct(private readonly BotApi $bot) {}

    /**
     * @throws TelegramException when Telegram does not know the chat or the bot is not in it
     */
    public function connect(int $chatId, User $admin): Group
    {
        $chat = $this->bot->getChat($chatId);
        $title = $chat['title'] ?? null;

        if (! in_array($chat['type'] ?? null, ['group', 'supergroup'], true) || ! is_string($title)) {
            throw new TelegramException('getChat', 0, 'This chat is not a group');
        }

        return DB::transaction(function () use ($chatId, $title, $admin) {
            $group = Group::query()->firstOrCreate(['chat_id' => $chatId], ['title' => $title]);
            $group->update(['title' => $title]);
            EventLog::record(EventType::GroupConnected, Actor::Admin, group: $group, user: $admin);

            return $this->checkRights($group);
        });
    }

    /**
     * R10: asks Telegram what the bot may do in the group.
     */
    public function checkRights(Group $group): Group
    {
        $botId = $this->bot->getMe()['id'] ?? null;
        $member = is_int($botId) ? $this->bot->getChatMember($group->chat_id, $botId) : [];
        $isAdmin = ($member['status'] ?? null) === 'administrator';

        $group->update([
            'bot_status' => is_string($member['status'] ?? null) ? $member['status'] : null,
            'can_invite_users' => $isAdmin && ($member['can_invite_users'] ?? false) === true,
            'can_restrict_members' => $isAdmin && ($member['can_restrict_members'] ?? false) === true,
            'invite_link' => $isAdmin ? $group->invite_link : null,
            'rights_checked_at' => now(),
        ]);

        return $group;
    }
}
