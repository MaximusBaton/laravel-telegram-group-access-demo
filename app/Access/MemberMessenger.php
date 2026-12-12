<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Jobs\SendTelegramMessage;
use App\Models\EventLog;
use App\Models\Member;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramForbiddenException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;

/**
 * Sends a message about an admin's action right away, so the admin sees whether it arrived.
 * The access change itself never depends on the message.
 */
final class MemberMessenger
{
    public function __construct(private readonly BotApi $bot) {}

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    public function sendNow(Member $member, string $html, ?array $replyMarkup = null): Delivery
    {
        $chatId = $member->telegram_id;

        if ($chatId === null || ! $member->can_message) {
            $this->notDelivered($member, 'The person blocked the bot or never started it.');

            return Delivery::NotDelivered;
        }

        try {
            $this->bot->sendMessage($chatId, $html, $replyMarkup);
        } catch (TelegramForbiddenException) {
            $member->update(['can_message' => false]);
            $this->notDelivered($member, 'The person blocked the bot.');

            return Delivery::NotDelivered;
        } catch (TelegramRateLimitedException|TelegramUnavailableException) {
            SendTelegramMessage::dispatch($chatId, $html, $replyMarkup);

            return Delivery::Later;
        } catch (TelegramException $e) {
            $this->notDelivered($member, 'Telegram refused: '.$e->description);

            return Delivery::NotDelivered;
        }

        return Delivery::Sent;
    }

    private function notDelivered(Member $member, string $reason): void
    {
        EventLog::record(EventType::MessageUndeliverable, Actor::Bot, member: $member, data: ['reason' => $reason]);
    }
}
