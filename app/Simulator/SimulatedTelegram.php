<?php

namespace App\Simulator;

use App\Models\Group;
use App\Models\SimulatedChatMember;
use App\Models\SimulatedUpdate;
use App\Models\SimulatedUser;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramForbiddenException;
use App\Telegram\FakeBotApi;
use App\Telegram\WebhookSecret;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Plays Telegram for TELEGRAM_DRIVER=fake. It knows only fictional accounts (simulated_users)
 * and sends updates to the bot's webhook, with the secret, in the format Telegram uses.
 */
final class SimulatedTelegram
{
    public const GROUP_CHAT_ID = -1001000000001;

    // What a person does.

    public function sendMessage(SimulatedUser $user, string $text): void
    {
        // Writing to a blocked bot is not possible in Telegram: "Restart" unblocks it first.
        if ($user->has_blocked_bot) {
            $this->setBlocked($user, false);
        }

        $message = [
            'from' => $user->toTelegram(),
            'chat' => $this->privateChat($user),
            'date' => now()->timestamp,
            'text' => $text,
        ];

        if (preg_match('~^/\S+~', $text, $command) === 1) {
            $message['entities'] = [['offset' => 0, 'length' => mb_strlen($command[0]), 'type' => 'bot_command']];
        }

        $this->deliver($user->id, 'message', $message);
    }

    /**
     * A t.me link to the bot (with a code) or the group's invite link.
     */
    public function openLink(SimulatedUser $user, string $url): void
    {
        $bot = preg_quote((string) config('telegram.bot_username'), '~');

        if (preg_match('~^https://t\.me/'.$bot.'(?:\?start=([A-Za-z0-9_-]{1,64}))?$~', $url, $match) === 1) {
            $this->sendMessage($user, isset($match[1]) ? '/start '.$match[1] : '/start');

            return;
        }

        $group = Group::query()->where('invite_link', $url)->first();

        if ($group === null) {
            throw new SimulatorException('This link does not work.');
        }

        if ($this->isInChat($group->chat_id, $user->id)) {
            throw new SimulatorException('You are already in the group.');
        }

        $this->deliver($user->id, 'chat_join_request', [
            'chat' => $this->groupChat($group),
            'from' => $user->toTelegram(),
            'user_chat_id' => $user->id,
            'date' => now()->timestamp,
            'invite_link' => $this->inviteLink($url),
        ]);
    }

    public function leaveGroup(SimulatedUser $user, Group $group): void
    {
        if (! $this->isInChat($group->chat_id, $user->id)) {
            throw new SimulatorException('You are not in the group.');
        }

        $this->setChatStatus($group->chat_id, $user->id, 'left');
        $this->deliver($user->id, 'chat_member', $this->chatMemberChange($group, $user, $user->toTelegram(), 'member', 'left'));
    }

    public function setBlocked(SimulatedUser $user, bool $blocked): void
    {
        if ($user->has_blocked_bot === $blocked) {
            return;
        }

        $user->update(['has_blocked_bot' => $blocked]);

        $this->deliver($user->id, 'my_chat_member', [
            'chat' => $this->privateChat($user),
            'from' => $user->toTelegram(),
            'date' => now()->timestamp,
            'old_chat_member' => ['user' => $this->botUser(), 'status' => $blocked ? 'member' : 'kicked'],
            'new_chat_member' => ['user' => $this->botUser(), 'status' => $blocked ? 'kicked' : 'member'],
        ]);
    }

    // What the bot does, through FakeBotApi.

    public function assertCanMessage(int $chatId): void
    {
        if (SimulatedUser::query()->whereKey($chatId)->where('has_blocked_bot', true)->exists()) {
            throw new TelegramForbiddenException('sendMessage', 403, 'Forbidden: bot was blocked by the user');
        }
    }

    public function approveJoinRequest(int $chatId, int $userId): void
    {
        $user = SimulatedUser::query()->find($userId);
        $group = Group::query()->where('chat_id', $chatId)->first();

        if ($user === null || $group === null) {
            return;
        }

        $this->setChatStatus($chatId, $userId, 'member');
        $change = $this->chatMemberChange($group, $user, $this->botUser(), 'left', 'member');

        // As in the Bot API: a person who joined by an invite link gets that link here.
        // (via_join_request is only for join requests sent without a link.)
        if ($group->invite_link !== null) {
            $change['invite_link'] = $this->inviteLink($group->invite_link);
        }

        $this->deliver($userId, 'chat_member', $change);
    }

    /**
     * @return array<string, mixed> A ChatInviteLink object
     */
    private function inviteLink(string $url): array
    {
        return [
            'invite_link' => $url,
            'creator' => $this->botUser(),
            'creates_join_request' => true,
            'is_primary' => false,
            'is_revoked' => false,
        ];
    }

    /**
     * unbanChatMember without only_if_banned: a member is removed and may join again later.
     */
    public function removeMember(int $chatId, int $userId): void
    {
        $user = SimulatedUser::query()->find($userId);
        $group = Group::query()->where('chat_id', $chatId)->first();

        if ($user === null || $group === null) {
            return;
        }

        $status = $this->chatStatus($chatId, $userId);

        // The same refusals as the real Bot API (R11).
        if ($status === 'creator') {
            throw new TelegramException('unbanChatMember', 400, "Bad Request: can't remove chat owner");
        }

        if ($status === 'administrator') {
            throw new TelegramException('unbanChatMember', 400, 'Bad Request: user is an administrator of the chat');
        }

        if ($status !== 'member') {
            return;
        }

        $this->setChatStatus($chatId, $userId, 'left');
        $this->deliver($userId, 'chat_member', $this->chatMemberChange($group, $user, $this->botUser(), 'member', 'left'));
    }

    public function chatStatus(int $chatId, int $userId): string
    {
        $status = SimulatedChatMember::query()->where('chat_id', $chatId)->where('user_id', $userId)->value('status');

        return is_string($status) ? $status : 'left';
    }

    private function isInChat(int $chatId, int $userId): bool
    {
        return in_array($this->chatStatus($chatId, $userId), SimulatedChatMember::IN_CHAT, true);
    }

    private function setChatStatus(int $chatId, int $userId, string $status): void
    {
        SimulatedChatMember::query()->updateOrCreate(['chat_id' => $chatId, 'user_id' => $userId], ['status' => $status]);
    }

    /**
     * @param  array<string, mixed>  $from
     * @return array<string, mixed>
     */
    private function chatMemberChange(Group $group, SimulatedUser $user, array $from, string $old, string $new): array
    {
        return [
            'chat' => $this->groupChat($group),
            'from' => $from,
            'date' => now()->timestamp,
            'old_chat_member' => ['user' => $user->toTelegram(), 'status' => $old],
            'new_chat_member' => ['user' => $user->toTelegram(), 'status' => $new],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function deliver(int $userId, string $type, array $body): void
    {
        // The row's auto-increment ID becomes the update_id.
        $row = SimulatedUpdate::query()->create(['user_id' => $userId, 'type' => $type, 'payload' => []]);

        if ($type === 'message') {
            $body = ['message_id' => $row->id] + $body;
        }

        $update = ['update_id' => $row->id, $type => $body];
        $row->update(['payload' => $update]);

        $response = Http::timeout(10)
            ->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => WebhookSecret::value()])
            ->post((string) config('telegram.simulator_webhook_url'), $update);

        if (! $response->successful()) {
            throw new RuntimeException("The webhook answered HTTP {$response->status()}.");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function privateChat(SimulatedUser $user): array
    {
        return array_filter([
            'id' => $user->id,
            'type' => 'private',
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
        ], fn ($value) => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function groupChat(Group $group): array
    {
        return ['id' => $group->chat_id, 'title' => $group->title, 'type' => 'supergroup'];
    }

    /**
     * @return array<string, mixed>
     */
    private function botUser(): array
    {
        return [
            'id' => FakeBotApi::BOT_ID,
            'is_bot' => true,
            'first_name' => 'Demo Access Bot',
            'username' => (string) config('telegram.bot_username'),
        ];
    }
}
