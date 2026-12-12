<?php

namespace App\Access;

use App\Models\Group;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use Illuminate\Support\Facades\Log;

/**
 * The group's join-request link, created by the bot when first needed.
 */
final class InviteLinks
{
    public function __construct(private readonly BotApi $bot) {}

    /**
     * Null when Telegram refuses, for example because the bot lacks can_invite_users.
     */
    public function forGroup(Group $group): ?string
    {
        if ($group->invite_link !== null) {
            return $group->invite_link;
        }

        try {
            $link = $this->bot->createChatInviteLink($group->chat_id, 'Access bot');
        } catch (TelegramException $e) {
            Log::warning("Could not create an invite link for group {$group->id}: {$e->getMessage()}");

            return null;
        }

        $group->forceFill(['invite_link' => $link])->save();

        return $link;
    }
}
