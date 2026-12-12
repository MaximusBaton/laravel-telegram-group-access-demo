<?php

namespace App\Telegram;

use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Handlers\ChatMemberHandler;
use App\Telegram\Handlers\GroupMessageHandler;
use App\Telegram\Handlers\JoinRequestHandler;
use App\Telegram\Handlers\MyChatMemberHandler;
use App\Telegram\Handlers\PrivateMessageHandler;

/**
 * Decides what to do with an update. Knows nothing about where it came from:
 * webhook, long polling or the simulator.
 */
final class UpdateHandler
{
    public function __construct(
        private readonly PrivateMessageHandler $privateMessages,
        private readonly GroupMessageHandler $groupMessages,
        private readonly JoinRequestHandler $joinRequests,
        private readonly ChatMemberHandler $chatMembers,
        private readonly MyChatMemberHandler $myChatMember,
        private readonly BotApi $bot,
    ) {}

    /**
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): void
    {
        if (is_array($update['message'] ?? null)) {
            if (data_get($update, 'message.chat.type') === 'private') {
                $this->privateMessages->handle($update['message']);
            } else {
                $this->groupMessages->handle($update['message']);
            }
        } elseif (is_array($update['chat_join_request'] ?? null)) {
            $this->joinRequests->handle($update['chat_join_request']);
        } elseif (is_array($update['chat_member'] ?? null)) {
            $this->chatMembers->handle($update['chat_member']);
        } elseif (is_array($update['my_chat_member'] ?? null)) {
            $this->myChatMember->handle($update['my_chat_member']);
        } elseif (is_string(data_get($update, 'callback_query.id'))) {
            $this->answerCallback((string) data_get($update, 'callback_query.id'));
        }
    }

    /**
     * The bot has no callback buttons; answering just stops the spinner on an old one.
     */
    private function answerCallback(string $id): void
    {
        try {
            $this->bot->answerCallbackQuery($id);
        } catch (TelegramException) {
            // Nothing to do: the button is outdated anyway.
        }
    }
}
