<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Member;
use App\Models\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Turns an access code into access to a group.
 */
final class CodeRedeemer
{
    public const MAX_FAILED_ATTEMPTS = 5;

    public const ATTEMPT_WINDOW_SECONDS = 600;

    // Telegram /start parameters: up to 64 characters of A-Z, a-z, 0-9, _ and -.
    public const CODE_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    public function __construct(private readonly Reminders $reminders) {}

    public function redeem(Member $member, string $code): RedeemResult
    {
        // R04: failed attempts are limited per Telegram ID.
        $key = 'code-attempts:'.$member->telegram_id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILED_ATTEMPTS)) {
            return new RedeemResult(RedeemOutcome::TooManyAttempts, retryAfterSeconds: RateLimiter::availableIn($key));
        }

        $accessCode = preg_match(self::CODE_PATTERN, $code) === 1
            ? AccessCode::query()->where('code_hash', AccessCode::hash($code))->first()
            : null;

        $result = $accessCode === null
            ? new RedeemResult(RedeemOutcome::Invalid)
            : $this->redeemAccessCode($member, $accessCode);

        if ($result->outcome === RedeemOutcome::Invalid) {
            RateLimiter::hit($key, self::ATTEMPT_WINDOW_SECONDS);
            // The person gets the same answer for unknown, used, expired and revoked codes; the log tells them apart.
            EventLog::record(EventType::CodeRejected, Actor::Bot, member: $member, data: [
                'code_last_four' => $accessCode?->last_four,
                'reason' => $accessCode === null ? 'unknown' : 'not_usable',
            ]);
        }

        return $result;
    }

    /**
     * Also called with a model loaded earlier: everything is checked again under a lock.
     */
    public function redeemAccessCode(Member $member, AccessCode $accessCode): RedeemResult
    {
        return DB::transaction(function () use ($member, $accessCode) {
            $code = AccessCode::query()->with('plan.group')->lockForUpdate()->find($accessCode->id);

            if ($code === null || ! $code->isUsable()) {
                return new RedeemResult(RedeemOutcome::Invalid);
            }

            $plan = $code->plan;
            $membership = Membership::query()
                ->where('member_id', $member->id)
                ->where('group_id', $plan->group_id)
                ->lockForUpdate()
                ->first();

            // Lifetime access cannot be improved: the code stays unused for someone else.
            if ($membership !== null && $membership->isActive() && $membership->ends_at === null) {
                return new RedeemResult(RedeemOutcome::AlreadyLifetime, $membership);
            }

            // R03: one conditional UPDATE counts the use, so two people cannot both take the last one.
            $consumed = AccessCode::query()
                ->whereKey($code->id)
                ->whereColumn('used_count', '<', 'max_uses')
                ->whereNull('revoked_at')
                ->increment('used_count');

            if ($consumed === 0) {
                return new RedeemResult(RedeemOutcome::Invalid);
            }

            $membership ??= new Membership([
                'member_id' => $member->id,
                'group_id' => $plan->group_id,
                'status' => MembershipStatus::None,
                'group_state' => GroupState::NotJoined,
            ]);

            if ($membership->exists && $membership->isActive() && $membership->ends_at !== null) {
                // R06 and renewals: a new code adds to the current end date, not to today.
                $outcome = $plan->isLifetime() ? RedeemOutcome::MadeLifetime : RedeemOutcome::Extended;
                $membership->ends_at = $plan->duration_days === null ? null : $membership->ends_at->copy()->addDays($plan->duration_days);
            } else {
                $outcome = RedeemOutcome::Granted;
                $membership->starts_at = now();
                $membership->ends_at = $plan->duration_days === null ? null : now()->addDays($plan->duration_days);

                // Removal had failed, so the person is still in the group.
                if ($membership->group_state === GroupState::RemovalFailed) {
                    $membership->group_state = GroupState::InGroup;
                }

                $membership->removal_error = null;
                $membership->removal_retry_at = null;
            }

            $membership->status = MembershipStatus::Active;
            $membership->plan_id = $plan->id;
            $membership->access_code_id = $code->id;
            $membership->save();

            $this->reminders->skipPointless($membership);

            EventLog::record(
                $outcome === RedeemOutcome::Granted ? EventType::AccessGranted : EventType::AccessExtended,
                Actor::Bot,
                $membership,
                data: [
                    'plan' => $plan->name,
                    'code_last_four' => $code->last_four,
                    'ends_at' => $membership->ends_at?->toIso8601String(),
                ],
            );

            return new RedeemResult($outcome, $membership);
        }, attempts: 3);
    }
}
