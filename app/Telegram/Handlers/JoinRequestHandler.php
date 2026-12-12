<?php

namespace App\Telegram\Handlers;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Jobs\SendTelegramMessage;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Telegram\BotApi;
use App\Telegram\BotMessages;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use Illuminate\Support\Facades\Log;

/**
 * Join requests from the invite link: approved only for a Telegram ID with active access (R05).
 * A forwarded link is useless to anyone else.
 */
final class JoinRequestHandler
{
    public function __construct(private readonly BotApi $bot) {}

    /**
     * @param  array<mixed>  $request
     */
    public function handle(array $request): void
    {
        $chatId = data_get($request, 'chat.id');
        $from = $request['from'] ?? null;

        if (! is_int($chatId) || ! is_array($from) || ! is_int($from['id'] ?? null)) {
            return;
        }

        $userId = $from['id'];
        $group = Group::query()->where('chat_id', $chatId)->first();

        if ($group === null) {
            // Not a group this bot manages.
            $this->call(fn () => $this->bot->declineChatJoinRequest($chatId, $userId));

            return;
        }

        $member = Member::fromTelegram($from);
        $membership = Membership::query()->where('member_id', $member->id)->where('group_id', $group->id)->first();

        if ($membership !== null && $membership->isActive()) {
            if ($this->call(fn () => $this->bot->approveChatJoinRequest($chatId, $userId))) {
                $membership->update(['group_state' => GroupState::InGroup]);
                EventLog::record(EventType::JoinApproved, Actor::Bot, $membership);
            }

            return;
        }

        $this->call(fn () => $this->bot->declineChatJoinRequest($chatId, $userId));
        EventLog::record(EventType::JoinDeclined, Actor::Bot, $membership, $member, $group);

        // A join request lets the bot write to the person for a few minutes, even if they never started it.
        $userChatId = $request['user_chat_id'] ?? null;

        if (is_int($userChatId)) {
            SendTelegramMessage::dispatch($userChatId, BotMessages::joinDeclined($group));
        }
    }

    /**
     * A request someone already handled in Telegram is not an error worth retrying.
     *
     * @param  callable(): void  $call
     */
    private function call(callable $call): bool
    {
        try {
            $call();

            return true;
        } catch (TelegramRateLimitedException|TelegramUnavailableException $e) {
            throw $e;
        } catch (TelegramException $e) {
            Log::info('Join request not handled: '.$e->getMessage());

            return false;
        }
    }
}
