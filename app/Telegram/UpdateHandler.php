<?php

namespace App\Telegram;

use App\Jobs\SendTelegramMessage;

/**
 * Decides what to do with an update. Knows nothing about where it came from:
 * webhook, long polling or the simulator.
 */
final class UpdateHandler
{
    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;

        if (is_array($message)) {
            $this->handleMessage($message);
        }
    }

    /**
     * @param  array<mixed>  $message
     */
    private function handleMessage(array $message): void
    {
        $chatId = data_get($message, 'chat.id');

        // The bot does not talk in the group itself.
        if (data_get($message, 'chat.type') !== 'private' || ! is_int($chatId)) {
            return;
        }

        SendTelegramMessage::dispatch($chatId, self::helpText());
    }

    public static function helpText(): string
    {
        return "I manage access to a private group.\n\n"
            ."Send me your access code, or open the link you were given.\n"
            ."/status – your access and the link to the group\n"
            .'/help – this message';
    }
}
