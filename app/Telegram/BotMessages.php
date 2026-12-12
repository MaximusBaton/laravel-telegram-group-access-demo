<?php

namespace App\Telegram;

use App\Enums\GroupState;
use App\Enums\ReminderKind;
use App\Models\Group;
use App\Models\Membership;
use Carbon\CarbonInterface;

/**
 * Everything the bot says. Messages use HTML parse mode: names and titles are always escaped (R15).
 */
final class BotMessages
{
    public static function help(): string
    {
        return "I manage access to a private group.\n\n"
            ."Send me your access code, or open the link you were given.\n\n"
            ."/status – your access and the link to the group\n"
            .'/help – this message';
    }

    public static function welcome(?string $firstName): string
    {
        $greeting = $firstName !== null && $firstName !== '' ? 'Hi, '.e($firstName).'!' : 'Hi!';

        return $greeting."\n\n".self::help();
    }

    public static function notUnderstood(): string
    {
        return "Sorry, I didn't understand that.\n\n".self::help();
    }

    public static function invalidCode(): string
    {
        return 'This code is not valid. Check it and try again.';
    }

    public static function tooManyAttempts(int $seconds): string
    {
        return 'Too many attempts. Please try again in '.max(1, (int) ceil($seconds / 60)).' min.';
    }

    public static function accessGranted(Group $group, ?CarbonInterface $endsAt): string
    {
        return $endsAt === null
            ? 'You now have lifetime access to '.self::title($group).'.'
            : 'Your access to '.self::title($group).' is active until '.self::date($endsAt).'.';
    }

    public static function accessExtended(Group $group, CarbonInterface $endsAt): string
    {
        return 'Your access to '.self::title($group).' is extended until '.self::date($endsAt).'.';
    }

    public static function accessMadeLifetime(Group $group): string
    {
        return 'Your access to '.self::title($group).' is now lifetime.';
    }

    public static function alreadyLifetime(Group $group): string
    {
        return 'You already have lifetime access to '.self::title($group).', so this code was not used. '
            .'You can pass it on to someone else.';
    }

    public static function joinHint(bool $inGroup, bool $hasLink): string
    {
        return match (true) {
            $inGroup => 'You are already in the group.',
            $hasLink => 'Tap the button to ask to join – I will approve your request right away.',
            default => 'The link to the group is not ready yet. Send /status in a few minutes.',
        };
    }

    public static function noAccess(): string
    {
        return "You don't have access yet. Send me your access code.";
    }

    /**
     * One block per group in /status.
     */
    public static function statusLine(Membership $membership, Group $group): string
    {
        $until = $membership->ends_at === null ? 'Lifetime access' : 'Active until '.self::date($membership->ends_at);
        $where = $membership->group_state === GroupState::InGroup ? 'You are in the group.' : 'You are not in the group yet.';

        return self::title($group)."\n".$until."\n".$where;
    }

    public static function joinDeclined(Group $group): string
    {
        return "I can't let you into ".self::title($group).": you don't have active access. "
            .'If you have an access code, send it to me.';
    }

    public static function reminder(Group $group, ReminderKind $kind, CarbonInterface $endsAt): string
    {
        $when = $kind === ReminderKind::ThreeDays ? 'in 3 days' : 'in less than 24 hours';

        return 'Your access to '.self::title($group).' ends '.$when.', on '.self::date($endsAt).".\n"
            .'To keep it, ask the group admin for a new code.';
    }

    public static function accessEnded(Group $group): string
    {
        return 'Your access to '.self::title($group).' has ended, so you are no longer in the group. '
            .'Send me a new code to get back in.';
    }

    public static function accessRevoked(Group $group): string
    {
        return 'Your access to '.self::title($group).' has been revoked. If you think this is a mistake, contact the group admin.';
    }

    /**
     * @return array<string, mixed>
     */
    public static function joinButton(string $inviteLink, string $label = 'Join the group'): array
    {
        return ['inline_keyboard' => [[['text' => $label, 'url' => $inviteLink]]]];
    }

    /**
     * The t.me link that opens the bot and sends it /start with the code.
     */
    public static function startLink(string $code): string
    {
        return 'https://t.me/'.config('telegram.bot_username').'?start='.$code;
    }

    public static function date(CarbonInterface $date): string
    {
        return $date->copy()->utc()->format('j M Y, H:i').' UTC';
    }

    private static function title(Group $group): string
    {
        return '<b>'.e($group->title).'</b>';
    }
}
