<?php

namespace App\Telegram;

use App\Models\FakeBotCall;
use App\Models\Group;
use Illuminate\Support\Str;

/**
 * TELEGRAM_DRIVER=fake: no network. Every call is recorded for the simulator
 * and answered the way Telegram would answer a successful call.
 */
final class FakeBotApi implements BotApi
{
    public const BOT_ID = 7000000001;

    public function getMe(): array
    {
        $this->record('getMe');

        return [
            'id' => self::BOT_ID,
            'is_bot' => true,
            'first_name' => 'Demo Access Bot',
            'username' => (string) config('telegram.bot_username'),
        ];
    }

    public function getUpdates(int $offset, int $timeout, array $allowedUpdates): array
    {
        // The simulator posts updates to the webhook; there is nothing to poll.
        return [];
    }

    public function setWebhook(string $url, string $secretToken, array $allowedUpdates): void
    {
        $this->record('setWebhook', ['url' => $url, 'allowed_updates' => $allowedUpdates]);
    }

    public function deleteWebhook(): void
    {
        $this->record('deleteWebhook');
    }

    public function getWebhookInfo(): array
    {
        return ['url' => '', 'pending_update_count' => 0];
    }

    public function sendMessage(int $chatId, string $html, ?array $replyMarkup = null): array
    {
        $call = $this->record('sendMessage', [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'reply_markup' => $replyMarkup,
        ]);

        return [
            'message_id' => $call->id,
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'date' => now()->timestamp,
            'text' => $html,
        ];
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null): void
    {
        $this->record('answerCallbackQuery', ['callback_query_id' => $callbackQueryId, 'text' => $text]);
    }

    public function createChatInviteLink(int $chatId, string $name): string
    {
        $link = 'https://t.me/+simulated'.Str::random(16);

        $this->record('createChatInviteLink', [
            'chat_id' => $chatId,
            'name' => $name,
            'creates_join_request' => true,
            'invite_link' => $link,
        ]);

        return $link;
    }

    public function approveChatJoinRequest(int $chatId, int $userId): void
    {
        $this->record('approveChatJoinRequest', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function declineChatJoinRequest(int $chatId, int $userId): void
    {
        $this->record('declineChatJoinRequest', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function unbanChatMember(int $chatId, int $userId): void
    {
        $this->record('unbanChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function getChat(int $chatId): array
    {
        $title = Group::query()->where('chat_id', $chatId)->value('title');

        return ['id' => $chatId, 'type' => 'supergroup', 'title' => is_string($title) ? $title : 'Simulated group'];
    }

    public function getChatMember(int $chatId, int $userId): array
    {
        if ($userId === self::BOT_ID) {
            return [
                'status' => 'administrator',
                'user' => ['id' => self::BOT_ID, 'is_bot' => true, 'first_name' => 'Demo Access Bot'],
                'can_invite_users' => true,
                'can_restrict_members' => true,
            ];
        }

        return ['status' => 'left', 'user' => ['id' => $userId, 'is_bot' => false, 'first_name' => 'Member']];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function record(string $method, array $params = []): FakeBotCall
    {
        return FakeBotCall::query()->create(['method' => $method, 'params' => $params]);
    }
}
