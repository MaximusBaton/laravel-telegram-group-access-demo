<?php

namespace App\Jobs;

use App\Enums\UpdateStatus;
use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\Member;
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
        ]);

        // Telegram reports the removal of an erased person a moment after the erasure. The bot
        // does not know them any more, so the stored copy keeps neither their name nor their ID.
        // People the bot never tracks (group admins) are treated the same way.
        $personId = $update->subject_id;

        if ($update->type === 'chat_member' && $personId !== null && ! Member::query()->where('telegram_id', $personId)->exists()) {
            $update->payload = self::withoutPerson($update->payload, $personId);
            $update->subject_id = null;
            $update->from_id = $update->from_id === $personId ? null : $update->from_id;
        }

        $update->save();
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function withoutPerson(array $data, int $telegramId): array
    {
        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            $data[$key] = ($value['id'] ?? null) === $telegramId && array_key_exists('first_name', $value)
                ? ['erased' => true]
                : self::withoutPerson($value, $telegramId);
        }

        return $data;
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
