<?php

namespace App\Telegram\Handlers;

use App\Access\CodeRedeemer;
use App\Access\InviteLinks;
use App\Access\RedeemOutcome;
use App\Enums\GroupState;
use App\Jobs\SendTelegramMessage;
use App\Models\Member;
use App\Telegram\BotMessages;

/**
 * Messages people send to the bot: /start with a code, a code on its own, /status, /help.
 */
final class PrivateMessageHandler
{
    // A word that looks like a code. Shorter words are treated as ordinary text.
    private const CODE_LIKE = '/^[A-Za-z0-9_-]{6,64}$/';

    public function __construct(
        private readonly CodeRedeemer $redeemer,
        private readonly InviteLinks $inviteLinks,
    ) {}

    /**
     * @param  array<mixed>  $message
     */
    public function handle(array $message): void
    {
        $from = $message['from'] ?? null;
        $chatId = data_get($message, 'chat.id');

        if (! is_array($from) || ! is_int($chatId)) {
            return;
        }

        $member = Member::fromTelegram($from);

        // Writing to the bot means it can write back, also after the person had blocked it.
        if (! $member->can_message) {
            $member->update(['can_message' => true]);
        }

        $text = is_string($message['text'] ?? null) ? trim($message['text']) : '';

        if (str_starts_with($text, '/')) {
            $parts = preg_split('/\s+/', $text, 2) ?: [$text];
            // "/start@demo_bot" in some clients: the bot username is dropped.
            $command = strtolower(explode('@', substr($parts[0], 1))[0]);
            $argument = trim($parts[1] ?? '');

            match ($command) {
                'start' => $argument !== ''
                    ? $this->redeem($chatId, $member, $argument)
                    : $this->reply($chatId, BotMessages::welcome($member->first_name)),
                'status' => $this->status($chatId, $member),
                'help' => $this->reply($chatId, BotMessages::help()),
                default => $this->reply($chatId, BotMessages::notUnderstood()),
            };

            return;
        }

        if (preg_match(self::CODE_LIKE, $text) === 1) {
            $this->redeem($chatId, $member, $text);

            return;
        }

        $this->reply($chatId, BotMessages::notUnderstood());
    }

    private function redeem(int $chatId, Member $member, string $code): void
    {
        $result = $this->redeemer->redeem($member, $code);
        $membership = $result->membership;

        if ($result->outcome === RedeemOutcome::TooManyAttempts) {
            $this->reply($chatId, BotMessages::tooManyAttempts($result->retryAfterSeconds));

            return;
        }

        if ($membership === null || $result->outcome === RedeemOutcome::Invalid) {
            $this->reply($chatId, BotMessages::invalidCode());

            return;
        }

        $group = $membership->group;

        if ($result->outcome === RedeemOutcome::AlreadyLifetime) {
            $this->reply($chatId, BotMessages::alreadyLifetime($group));

            return;
        }

        $text = match (true) {
            $result->outcome === RedeemOutcome::MadeLifetime => BotMessages::accessMadeLifetime($group),
            $result->outcome === RedeemOutcome::Extended && $membership->ends_at !== null => BotMessages::accessExtended($group, $membership->ends_at),
            default => BotMessages::accessGranted($group, $membership->ends_at),
        };

        $inGroup = $membership->group_state === GroupState::InGroup;
        $link = $inGroup ? null : $this->inviteLinks->forGroup($group);

        $this->reply(
            $chatId,
            $text."\n\n".BotMessages::joinHint($inGroup, $link !== null),
            $link !== null ? BotMessages::joinButton($link) : null,
        );
    }

    private function status(int $chatId, Member $member): void
    {
        $memberships = $member->memberships()->with('group')->get()->filter->isActive();

        if ($memberships->isEmpty()) {
            $this->reply($chatId, BotMessages::noAccess());

            return;
        }

        foreach ($memberships as $membership) {
            $inGroup = $membership->group_state === GroupState::InGroup;
            $link = $inGroup ? null : $this->inviteLinks->forGroup($membership->group);

            $this->reply(
                $chatId,
                BotMessages::statusLine($membership, $membership->group),
                $link !== null ? BotMessages::joinButton($link) : null,
            );
        }
    }

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    private function reply(int $chatId, string $html, ?array $replyMarkup = null): void
    {
        SendTelegramMessage::dispatch($chatId, $html, $replyMarkup);
    }
}
