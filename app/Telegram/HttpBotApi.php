<?php

namespace App\Telegram;

use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * The real Telegram Bot API over HTTPS.
 */
final class HttpBotApi implements BotApi
{
    private const TIMEOUT = 10;

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $apiUrl = 'https://api.telegram.org',
    ) {
        if ($token === '') {
            throw new InvalidArgumentException('TELEGRAM_BOT_TOKEN is not set.');
        }
    }

    public function getMe(): array
    {
        return $this->callForArray('getMe');
    }

    public function getUpdates(int $offset, int $timeout, array $allowedUpdates): array
    {
        $updates = $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => $allowedUpdates,
        ], httpTimeout: $timeout + self::TIMEOUT);

        if (! is_array($updates) || ! array_is_list($updates)) {
            throw new TelegramException('getUpdates', 0, 'Unexpected result');
        }

        /** @var list<array<string, mixed>> $updates */
        return $updates;
    }

    public function setWebhook(string $url, string $secretToken, array $allowedUpdates): void
    {
        $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
        ]);
    }

    public function deleteWebhook(): void
    {
        $this->call('deleteWebhook');
    }

    public function getWebhookInfo(): array
    {
        return $this->callForArray('getWebhookInfo');
    }

    public function sendMessage(int $chatId, string $html, ?array $replyMarkup = null): array
    {
        $params = [
            'chat_id' => $chatId,
            'text' => $html,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];

        if ($replyMarkup !== null) {
            $params['reply_markup'] = $replyMarkup;
        }

        return $this->callForArray('sendMessage', $params);
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null): void
    {
        $this->call('answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackQueryId,
            'text' => $text,
        ], fn ($value) => $value !== null));
    }

    public function createChatInviteLink(int $chatId, string $name): string
    {
        $link = $this->callForArray('createChatInviteLink', [
            'chat_id' => $chatId,
            'name' => $name,
            'creates_join_request' => true,
        ]);

        if (! is_string($link['invite_link'] ?? null)) {
            throw new TelegramException('createChatInviteLink', 0, 'Unexpected result');
        }

        return $link['invite_link'];
    }

    public function approveChatJoinRequest(int $chatId, int $userId): void
    {
        $this->call('approveChatJoinRequest', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function declineChatJoinRequest(int $chatId, int $userId): void
    {
        $this->call('declineChatJoinRequest', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function unbanChatMember(int $chatId, int $userId): void
    {
        // Without only_if_banned this removes a current member and leaves them free to rejoin.
        $this->call('unbanChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    public function getChat(int $chatId): array
    {
        return $this->callForArray('getChat', ['chat_id' => $chatId]);
    }

    public function getChatMember(int $chatId, int $userId): array
    {
        return $this->callForArray('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callForArray(string $method, array $params = []): array
    {
        $result = $this->call($method, $params);

        if (! is_array($result)) {
            throw new TelegramException($method, 0, 'Unexpected result');
        }

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function call(string $method, array $params = [], int $httpTimeout = self::TIMEOUT): mixed
    {
        try {
            $response = Http::acceptJson()
                ->timeout($httpTimeout)
                ->connectTimeout(5)
                // Encoded as an object: with no parameters the body is {}, not [].
                ->withBody(json_encode((object) $params, JSON_THROW_ON_ERROR), 'application/json')
                ->post("{$this->apiUrl}/bot{$this->token}/{$method}");
        } catch (ConnectionException|TransferException $e) {
            // The original exception is not chained: its message and request contain the token in the URL.
            throw new TelegramUnavailableException($method, 0, $this->redact($e->getMessage()));
        }

        $body = $response->json();

        if (is_array($body) && ($body['ok'] ?? null) === true) {
            return $body['result'] ?? null;
        }

        $errorCode = is_array($body) && is_int($body['error_code'] ?? null) ? $body['error_code'] : $response->status();
        $description = is_array($body) && is_string($body['description'] ?? null) ? $body['description'] : 'HTTP '.$response->status();
        /** @var array<string, mixed> $parameters */
        $parameters = is_array($body) && is_array($body['parameters'] ?? null) ? $body['parameters'] : [];

        throw TelegramException::fromError($method, $errorCode, $this->redact($description), $parameters);
    }

    private function redact(string $text): string
    {
        return str_replace([$this->token, rawurlencode($this->token)], '[bot-token]', $text);
    }
}
