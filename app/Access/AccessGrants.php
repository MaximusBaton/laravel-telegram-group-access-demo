<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Jobs\RemoveFromGroup;
use App\Jobs\SendTelegramMessage;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\User;
use App\Telegram\BotMessages;
use Illuminate\Support\Facades\DB;

/**
 * Gives, extends and takes away access. The same rules for codes, the admin panel and the API.
 */
final class AccessGrants
{
    public function __construct(private readonly Reminders $reminders) {}

    /**
     * Access for $days, or lifetime when null. Active access is extended from its end date (R06);
     * anything else starts now. Call in a transaction, with the membership row locked.
     */
    public function apply(
        Membership $membership,
        ?int $days,
        Actor $actor,
        ?Plan $plan = null,
        ?AccessCode $code = null,
        ?User $user = null,
    ): RedeemOutcome {
        if ($membership->exists && $membership->isActive() && $membership->ends_at !== null) {
            $outcome = $days === null ? RedeemOutcome::MadeLifetime : RedeemOutcome::Extended;
            $membership->ends_at = $days === null ? null : $membership->ends_at->copy()->addDays($days);
        } else {
            $outcome = RedeemOutcome::Granted;
            $membership->starts_at = now();
            $membership->ends_at = $days === null ? null : now()->addDays($days);

            // Removal had failed, so the person is still in the group.
            if ($membership->group_state === GroupState::RemovalFailed) {
                $membership->group_state = GroupState::InGroup;
            }

            $membership->removal_error = null;
            $membership->removal_retry_at = null;
        }

        $membership->status = MembershipStatus::Active;
        $membership->plan_id = $plan->id ?? $membership->plan_id;
        $membership->access_code_id = $code->id ?? $membership->access_code_id;
        $membership->save();

        $this->reminders->skipPointless($membership);

        EventLog::record(
            $outcome === RedeemOutcome::Granted ? EventType::AccessGranted : EventType::AccessExtended,
            $actor,
            $membership,
            data: array_filter([
                'plan' => $plan?->name,
                'days' => $days,
                'code_last_four' => $code?->last_four,
                'ends_at' => $membership->ends_at?->toIso8601String() ?? 'lifetime',
            ], fn ($value) => $value !== null),
            user: $user,
        );

        return $outcome;
    }

    /**
     * Access given by an admin: the same rules as a code. Lifetime access is never shortened.
     */
    public function grantByAdmin(Member $member, Group $group, ?int $days, User $admin): RedeemOutcome
    {
        return DB::transaction(function () use ($member, $group, $days, $admin) {
            $membership = Membership::query()
                ->where('member_id', $member->id)
                ->where('group_id', $group->id)
                ->lockForUpdate()
                ->first();

            if ($membership !== null && $membership->isActive() && $membership->ends_at === null) {
                return RedeemOutcome::AlreadyLifetime;
            }

            $membership ??= new Membership([
                'member_id' => $member->id,
                'group_id' => $group->id,
                'status' => MembershipStatus::None,
                'group_state' => GroupState::NotJoined,
            ]);

            return $this->apply($membership, $days, Actor::Admin, user: $admin);
        }, attempts: 3);
    }

    /**
     * Ends access at once and removes the person from the group. Safe to call again.
     */
    public function revoke(Membership $membership, Actor $actor, ?User $user = null): void
    {
        DB::transaction(function () use ($membership, $actor, $user) {
            $membership = Membership::query()->with('member', 'group')->lockForUpdate()->findOrFail($membership->id);

            if (! $membership->isActive()) {
                // Nothing to end; a person still in the group without access is removed all the same.
                $this->removeIfInGroup($membership);

                return;
            }

            $membership->update(['status' => MembershipStatus::Revoked]);
            EventLog::record(EventType::AccessRevoked, $actor, $membership, user: $user);
            $this->removeIfInGroup($membership);

            $member = $membership->member;

            if ($member->can_message && $member->telegram_id !== null) {
                SendTelegramMessage::dispatch($member->telegram_id, BotMessages::accessRevoked($membership->group));
            }
        });
    }

    /**
     * For a failed removal, or someone the admin decided should not be in the group (R12).
     */
    public function removeFromGroup(Membership $membership): void
    {
        DB::transaction(function () use ($membership) {
            $membership = Membership::query()->lockForUpdate()->findOrFail($membership->id);
            $membership->update(['removal_retry_at' => null]);
            $this->removeIfInGroup($membership);
        });
    }

    private function removeIfInGroup(Membership $membership): void
    {
        if (in_array($membership->group_state, [GroupState::InGroup, GroupState::RemovalFailed], true)) {
            RemoveFromGroup::dispatch($membership->id);
        }
    }
}
