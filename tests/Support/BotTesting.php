<?php

namespace Tests\Support;

use App\Models\FakeBotCall;
use Illuminate\Support\Collection;

/**
 * Sends updates through the real webhook and reads what the fake driver recorded.
 * The test queue is synchronous, so everything has happened when the call returns.
 */
trait BotTesting
{
    use TelegramUpdates;

    private int $nextUpdateId = 1;

    /**
     * @param  array<string, mixed>  $update
     */
    protected function sendUpdate(array $update): void
    {
        $this->postJson('/api/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->assertOk();
    }

    protected function say(int $userId, string $text, string $firstName = 'Anna'): void
    {
        $this->sendUpdate($this->privateMessage($this->nextUpdateId++, $userId, $text, $firstName));
    }

    /**
     * @return Collection<int, FakeBotCall>
     */
    protected function botCalls(string $method): Collection
    {
        return FakeBotCall::query()->where('method', $method)->orderBy('id')->get();
    }

    /**
     * @return list<string>
     */
    protected function messagesTo(int $chatId): array
    {
        return array_values($this->botCalls('sendMessage')
            ->filter(fn (FakeBotCall $call) => $call->params['chat_id'] === $chatId)
            ->map(fn (FakeBotCall $call) => (string) $call->params['text'])
            ->all());
    }

    protected function lastMessageTo(int $chatId): string
    {
        $messages = $this->messagesTo($chatId);
        $this->assertNotEmpty($messages, "The bot sent nothing to {$chatId}.");

        return $messages[count($messages) - 1];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function lastMarkupTo(int $chatId): ?array
    {
        $call = $this->botCalls('sendMessage')->last(fn (FakeBotCall $call) => $call->params['chat_id'] === $chatId);

        /** @var array<string, mixed>|null */
        return $call?->params['reply_markup'];
    }

    /**
     * @param  array<string, mixed>  $user
     * @return array<string, mixed>
     */
    protected function joinRequest(int $chatId, array $user): array
    {
        return [
            'update_id' => $this->nextUpdateId++,
            'chat_join_request' => [
                'chat' => ['id' => $chatId, 'title' => 'Sample Members Club', 'type' => 'supergroup'],
                'from' => $user,
                'user_chat_id' => $user['id'],
                'date' => 1765540800,
                'invite_link' => ['invite_link' => 'https://t.me/+forwarded', 'creates_join_request' => true, 'is_primary' => false, 'is_revoked' => false],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function user(int $id, string $firstName = 'Anna'): array
    {
        return ['id' => $id, 'is_bot' => false, 'first_name' => $firstName];
    }
}
