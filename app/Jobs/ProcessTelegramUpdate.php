<?php

namespace App\Jobs;

use App\Enums\UpdateStatus;
use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\TelegramUpdate;
use App\Telegram\Handlers\PrivateMessageHandler;
use App\Telegram\UpdateHandler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

final class ProcessTelegramUpdate implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 120];

    public function __construct(public readonly int $telegramUpdateId) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectTelegramRateLimit];
    }

    public function handle(UpdateHandler $handler): void
    {
        $update = TelegramUpdate::query()->find($this->telegramUpdateId);

        // Gone (erased) or already handled.
        if ($update === null || $update->status !== UpdateStatus::Pending) {
            return;
        }

        $handler->handle($update->payload);

        $update->forceFill([
            'payload' => self::withoutCodes($update->payload),
            'status' => UpdateStatus::Processed,
            'processed_at' => now(),
            'error' => null,
        ])->save();
    }

    /**
     * Access codes are kept only as hashes, so the copy of the message is not left with one either.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function withoutCodes(array $payload): array
    {
        $text = data_get($payload, 'message.text');

        if (data_get($payload, 'message.chat.type') !== 'private' || ! is_string($text)) {
            return $payload;
        }

        $text = trim($text);

        if (preg_match('~^/start(@\S+)?\s+\S~i', $text) === 1) {
            data_set($payload, 'message.text', '/start [code hidden]');
        } elseif (preg_match(PrivateMessageHandler::CODE_LIKE, $text) === 1) {
            data_set($payload, 'message.text', '[code hidden]');
        }

        return $payload;
    }

    public function failed(?Throwable $exception): void
    {
        $update = TelegramUpdate::query()->find($this->telegramUpdateId);

        $update?->forceFill([
            'payload' => self::withoutCodes($update->payload),
            'status' => UpdateStatus::Failed,
            'error' => Str::limit((string) $exception?->getMessage(), 1000),
        ])->save();
    }
}
