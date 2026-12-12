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

    public const BASIC_GROUP = 'This is a basic group, and the bot needs a supergroup: '
        .'the Telegram method the bot uses to remove people works only in supergroups. '
        .'When this group becomes a supergroup, connect it again with its new chat ID.';

    public const NOT_A_GROUP = 'This chat is not a group.';

    /**
     * Only supergroups: the bot removes people with unbanChatMember, which the Bot API offers
     * for supergroups (and channels). A connected group that later becomes a supergroup is
     * followed automatically (R14).
     *
     * @throws TelegramException when Telegram does not know the chat or the bot is not in it
     * @throws GroupNotSupported for a basic group, a channel or a private chat
     */
    public function connect(int $chatId, User $admin): Group
    {
        $chat = $this->bot->getChat($chatId);
        $title = $chat['title'] ?? null;
        $type = $chat['type'] ?? null;

        if ($type === 'group') {
            throw new GroupNotSupported(self::BASIC_GROUP);
        }

        if ($type !== 'supergroup' || ! is_string($title)) {
            throw new GroupNotSupported(self::NOT_A_GROUP);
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
