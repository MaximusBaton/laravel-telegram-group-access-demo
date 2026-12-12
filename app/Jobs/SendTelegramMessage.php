<?php

namespace App\Jobs;

use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\Member;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramForbiddenException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a message from the queue. The text is HTML: escape anything a user wrote.
 */
final class SendTelegramMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 120];

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    public function __construct(
        public readonly int $chatId,
        public readonly string $html,
        public readonly ?array $replyMarkup = null,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectTelegramRateLimit];
    }

    public function handle(BotApi $bot): void
    {
        try {
            $bot->sendMessage($this->chatId, $this->html, $this->replyMarkup);
        } catch (TelegramForbiddenException) {
            // The person blocked the bot: retrying will not help.
            Member::query()->where('telegram_id', $this->chatId)->update(['can_message' => false]);
        } catch (TelegramRateLimitedException|TelegramUnavailableException $e) {
            throw $e;
        } catch (TelegramException $e) {
            // Any other error (bad request) will not go away by itself.
            $this->fail($e);
        }
    }
}
