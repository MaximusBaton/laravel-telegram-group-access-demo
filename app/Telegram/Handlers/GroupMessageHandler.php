<?php

namespace App\Telegram\Handlers;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Models\EventLog;
use App\Models\Group;

/**
 * Messages in groups. The bot never answers there; it only notices a group becoming a supergroup.
 */
final class GroupMessageHandler
{
    /**
     * @param  array<mixed>  $message
     */
    public function handle(array $message): void
    {
        $chatId = data_get($message, 'chat.id');
        $migrateTo = $message['migrate_to_chat_id'] ?? null;
        $migrateFrom = $message['migrate_from_chat_id'] ?? null;

        // R14: the old group announces the new ID, and the new supergroup the old one.
        if (is_int($chatId) && is_int($migrateTo)) {
            $this->migrate($chatId, $migrateTo);
        } elseif (is_int($chatId) && is_int($migrateFrom)) {
            $this->migrate($migrateFrom, $chatId);
        }
    }

    private function migrate(int $oldChatId, int $newChatId): void
    {
        $group = Group::query()->where('chat_id', $oldChatId)->first();

        if ($group === null) {
            return;
        }

        // The invite link belonged to the old chat.
        $group->update(['chat_id' => $newChatId, 'invite_link' => null]);
        EventLog::record(EventType::GroupMigrated, Actor::Bot, group: $group, data: ['from' => $oldChatId, 'to' => $newChatId]);
    }
}
