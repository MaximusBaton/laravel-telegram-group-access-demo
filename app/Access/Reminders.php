<?php

namespace App\Access;

use App\Enums\MembershipStatus;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Jobs\SendReminder;
use App\Models\Membership;
use App\Models\MembershipReminder;
use Illuminate\Support\Facades\DB;

final class Reminders
{
    /**
     * Reminders that would be due at once are pointless: a 2-day access gets no "3 days left" message.
     */
    public function skipPointless(Membership $membership): void
    {
        foreach (ReminderKind::cases() as $kind) {
            if ($membership->ends_at !== null && $membership->ends_at->lte(now()->addDays($kind->days()))) {
                $this->claim($membership, $kind, ReminderStatus::Skipped);
            }
        }
    }

    /**
     * Queues the reminders that are due. Safe to run any number of times (R16).
     */
    public function sendDue(): void
    {
        foreach (ReminderKind::cases() as $kind) {
            $due = Membership::query()
                ->where('status', MembershipStatus::Active)
                ->whereNotNull('ends_at')
                ->where('ends_at', '>', now())
                ->where('ends_at', '<=', now()->addDays($kind->days()))
                // After a pause of the scheduler, a "3 days left" reminder is stale once less than a day is left.
                ->when($kind === ReminderKind::ThreeDays, fn ($query) => $query->where('ends_at', '>', now()->addDay()))
                ->get();

            foreach ($due as $membership) {
                DB::transaction(function () use ($membership, $kind) {
                    $reminder = $this->claim($membership, $kind, ReminderStatus::Pending);

                    if ($reminder !== null) {
                        SendReminder::dispatch($reminder->id);
                    }
                });
            }
        }
    }

    /**
     * Inserts the reminder row; the unique key (membership, kind, end date) makes this happen once.
     */
    private function claim(Membership $membership, ReminderKind $kind, ReminderStatus $status): ?MembershipReminder
    {
        $inserted = MembershipReminder::query()->insertOrIgnore([
            'membership_id' => $membership->id,
            'kind' => $kind->value,
            'ends_at' => $membership->ends_at,
            'status' => $status->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted === 0) {
            return null;
        }

        return MembershipReminder::query()
            ->where('membership_id', $membership->id)
            ->where('kind', $kind->value)
            ->where('ends_at', $membership->ends_at)
            ->first();
    }
}
