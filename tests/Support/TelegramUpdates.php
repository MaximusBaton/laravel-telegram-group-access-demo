<?php

namespace Tests\Support;

/**
 * Updates in the format Telegram sends them.
 */
trait TelegramUpdates
{
    /**
     * @return array<string, mixed>
     */
    protected function privateMessage(int $updateId, int $userId, string $text, string $firstName = 'Anna'): array
    {
        $user = ['id' => $userId, 'is_bot' => false, 'first_name' => $firstName, 'language_code' => 'en'];

        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => $user,
                'chat' => ['id' => $userId, 'first_name' => $firstName, 'type' => 'private'],
                'date' => 1765540800,
                'text' => $text,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function groupMessage(int $updateId, int $chatId, int $userId, string $text): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => $userId, 'is_bot' => false, 'first_name' => 'Alex'],
                'chat' => ['id' => $chatId, 'title' => 'Sample Members Club', 'type' => 'supergroup'],
                'date' => 1765540800,
                'text' => $text,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function chatMemberUpdate(int $updateId, int $chatId, int $adminId, int $userId, string $oldStatus, string $newStatus): array
    {
        return [
            'update_id' => $updateId,
            'chat_member' => [
                'chat' => ['id' => $chatId, 'title' => 'Sample Members Club', 'type' => 'supergroup'],
                'from' => ['id' => $adminId, 'is_bot' => false, 'first_name' => 'Maria'],
                'date' => 1765540800,
                'old_chat_member' => ['user' => ['id' => $userId, 'is_bot' => false, 'first_name' => 'Daniel'], 'status' => $oldStatus],
                'new_chat_member' => ['user' => ['id' => $userId, 'is_bot' => false, 'first_name' => 'Daniel'], 'status' => $newStatus],
            ],
        ];
    }
}
