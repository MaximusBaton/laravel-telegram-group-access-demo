<?php

namespace App\Jobs;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\EventLog;
use App\Models\MembershipReminder;
use App\Telegram\BotApi;
use App\Telegram\BotMessages;
use App\Telegram\Exceptions\TelegramForbiddenException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 120];

    public function __construct(public readonly int $reminderId) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectTelegramRateLimit];
    }

    public function handle(BotApi $bot): void
    {
        $reminder = MembershipReminder::query()->with('membership.member', 'membership.group')->find($this->reminderId);

        if ($reminder === null || $reminder->status !== ReminderStatus::Pending) {
            return;
        }

        $membership = $reminder->membership;
        $member = $membership->member;

        // R16: by the time the job runs, access may have been extended, revoked or nearly over.
        $stale = ! $membership->isActive()
            || $membership->ends_at === null
            || ! $membership->ends_at->equalTo($reminder->ends_at)
            || ($reminder->kind === ReminderKind::ThreeDays && $membership->ends_at->lte(now()->addDay()));

        if ($stale) {
            $reminder->update(['status' => ReminderStatus::Skipped]);

            return;
        }

        // R07: the person blocked the bot. Marked once, never retried.
        if (! $member->can_message || $member->telegram_id === null) {
            $this->undeliverable($reminder);

            return;
        }

        try {
            $bot->sendMessage($member->telegram_id, BotMessages::reminder($membership->group, $reminder->kind, $membership->ends_at));
        } catch (TelegramForbiddenException) {
            $member->update(['can_message' => false]);
            $this->undeliverable($reminder);

            return;
        }

        $reminder->update(['status' => ReminderStatus::Sent]);
        EventLog::record(EventType::ReminderSent, Actor::Bot, $membership, data: ['kind' => $reminder->kind->value]);
    }

    private function undeliverable(MembershipReminder $reminder): void
    {
        $reminder->update(['status' => ReminderStatus::Undeliverable]);
        EventLog::record(EventType::ReminderUndeliverable, Actor::Bot, $reminder->membership, data: ['kind' => $reminder->kind->value]);
    }
}
