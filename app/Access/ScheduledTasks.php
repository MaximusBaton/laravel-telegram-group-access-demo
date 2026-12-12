<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Jobs\RemoveFromGroup;
use App\Jobs\SendTelegramMessage;
use App\Models\EventLog;
use App\Models\Membership;
use App\Telegram\BotMessages;
use Illuminate\Support\Facades\DB;

/**
 * What the scheduler does every minute. Every step can run twice or late without harm (R16).
 */
final class ScheduledTasks
{
    public function __construct(private readonly Reminders $reminders) {}

    public function run(): void
    {
        $this->expireAccess();
        $this->retryFailedRemovals();
        $this->reminders->sendDue();
    }

    public function expireAccess(): void
    {
        $ids = Membership::query()
            ->where('status', MembershipStatus::Active)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                // R06: read again under a lock; it may have been extended since the list was made.
                $membership = Membership::query()->with('member', 'group')->lockForUpdate()->find((int) $id);

                if ($membership === null || $membership->status !== MembershipStatus::Active || $membership->isActive()) {
                    return;
                }

                $membership->update(['status' => MembershipStatus::Expired]);
                EventLog::record(EventType::AccessExpired, Actor::Bot, $membership);

                if (in_array($membership->group_state, [GroupState::InGroup, GroupState::RemovalFailed], true)) {
                    RemoveFromGroup::dispatch($membership->id);
                }

                $member = $membership->member;

                if ($member->can_message && $member->telegram_id !== null) {
                    SendTelegramMessage::dispatch($member->telegram_id, BotMessages::accessEnded($membership->group));
                }
            });
        }
    }

    /**
     * R09: removals that failed because Telegram was down or refused are tried again.
     */
    public function retryFailedRemovals(): void
    {
        $ids = Membership::query()
            ->where('group_state', GroupState::RemovalFailed)
            ->where('status', '!=', MembershipStatus::Active)
            ->whereNotNull('removal_retry_at')
            ->where('removal_retry_at', '<=', now())
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id) {
                $claimed = Membership::query()
                    ->whereKey($id)
                    ->whereNotNull('removal_retry_at')
                    ->where('removal_retry_at', '<=', now())
                    ->update(['removal_retry_at' => null]);

                // Another run already took it.
                if ($claimed === 1) {
                    RemoveFromGroup::dispatch($id);
                }
            });
        }
    }
}
