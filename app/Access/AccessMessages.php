<?php

namespace App\Access;

use App\Enums\GroupState;
use App\Models\Membership;
use App\Telegram\BotMessages;

/**
 * What the bot tells a person whose access was given or extended, by a code or by an admin:
 * until when, and the "Join the group" button if they are not in the group.
 */
final class AccessMessages
{
    public function __construct(private readonly InviteLinks $inviteLinks) {}

    /**
     * @return array{0: string, 1: array<string, mixed>|null} The HTML text and the reply markup
     */
    public function granted(Membership $membership, RedeemOutcome $outcome): array
    {
        $group = $membership->group;

        $text = match (true) {
            $outcome === RedeemOutcome::MadeLifetime => BotMessages::accessMadeLifetime($group),
            $outcome === RedeemOutcome::Extended && $membership->ends_at !== null => BotMessages::accessExtended($group, $membership->ends_at),
            default => BotMessages::accessGranted($group, $membership->ends_at),
        };

        $inGroup = $membership->group_state === GroupState::InGroup;
        $link = $inGroup ? null : $this->inviteLinks->forGroup($group);

        return [
            $text."\n\n".BotMessages::joinHint($inGroup, $link !== null),
            $link !== null ? BotMessages::joinButton($link) : null,
        ];
    }
}
