<?php

namespace App\Telegram;

use App\Telegram\Exceptions\TelegramException;

/**
 * The Telegram Bot API methods this app uses.
 *
 * Messages are sent with parse_mode HTML: callers escape user-supplied text.
 *
 * @throws TelegramException from every method
 */
interface BotApi
{
    /**
     * @return array<string, mixed>
     */
    public function getMe(): array;

    /**
     * @param  list<string>  $allowedUpdates
     * @return list<array<string, mixed>>
     */
    public function getUpdates(int $offset, int $timeout, array $allowedUpdates): array;

    /**
     * @param  list<string>  $allowedUpdates
     */
    public function setWebhook(string $url, string $secretToken, array $allowedUpdates): void;

    public function deleteWebhook(): void;

    /**
     * @return array<string, mixed>
     */
    public function getWebhookInfo(): array;

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     * @return array<string, mixed> The sent message
     */
    public function sendMessage(int $chatId, string $html, ?array $replyMarkup = null): array;

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null): void;

    /**
     * Creates an invite link that sends join requests to the bot instead of letting people in.
     */
    public function createChatInviteLink(int $chatId, string $name): string;

    public function approveChatJoinRequest(int $chatId, int $userId): void;

    public function declineChatJoinRequest(int $chatId, int $userId): void;

    /**
     * Removes a member from a supergroup and lets them join again later.
     */
    public function unbanChatMember(int $chatId, int $userId): void;

    /**
     * @return array<string, mixed>
     */
    public function getChat(int $chatId): array;

    /**
     * @return array<string, mixed>
     */
    public function getChatMember(int $chatId, int $userId): array;
}
