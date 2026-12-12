<?php

namespace App\Jobs;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Jobs\Middleware\RespectTelegramRateLimit;
use App\Models\EventLog;
use App\Models\Membership;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramException;
use App\Telegram\Exceptions\TelegramRateLimitedException;
use App\Telegram\Exceptions\TelegramUnavailableException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Removes a person whose access is over from the group.
 */
final class RemoveFromGroup implements ShouldQueue
{
    use Queueable;

    public const RETRY_AFTER_OUTAGE_MINUTES = 15;

    public const RETRY_AFTER_REFUSAL_MINUTES = 60;

    // Reasons shown to the group owner in the admin panel.
    public const NO_RESPONSE = 'Telegram did not respond.';

    public const GROUP_ADMIN = "This person is a group admin, so the bot can't remove them. Take away their admin rights in Telegram first.";

    public const REFUSED = 'Telegram did not let the bot remove this person. Check that the bot is still a group admin with the "Ban users" right.';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $membershipId) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectTelegramRateLimit];
    }

    public function handle(BotApi $bot): void
    {
        DB::transaction(function () use ($bot) {
            // R06: read again under a lock. Access renewed a moment ago means nobody is removed.
            $membership = Membership::query()->with('group', 'member')->lockForUpdate()->find($this->membershipId);

            if ($membership === null || $membership->isActive()) {
                return;
            }

            if (! in_array($membership->group_state, [GroupState::InGroup, GroupState::RemovalFailed], true)) {
                return;
            }

            $userId = $membership->member->telegram_id;

            if ($userId === null) {
                return;
            }

            try {
                // One call: removes the member and lets them rejoin later with a new code.
                $bot->unbanChatMember($membership->group->chat_id, $userId);
            } catch (TelegramRateLimitedException|TelegramUnavailableException $e) {
                // R08, R09: the queue retries with a pause.
                throw $e;
            } catch (TelegramException $e) {
                $this->refused($membership, $e);

                return;
            }

            $membership->update([
                'group_state' => GroupState::Left,
                'removal_error' => null,
                'removal_retry_at' => null,
            ]);
            EventLog::record(EventType::MemberRemoved, Actor::Bot, $membership);
        });
    }

    /**
     * Telegram is still unavailable after all retries (R09): the scheduler tries again later.
     */
    public function failed(?Throwable $exception): void
    {
        $membership = Membership::query()->find($this->membershipId);

        if ($membership === null) {
            return;
        }

        // The admin panel shows the reason in plain words; the details go to the event log.
        $membership->update([
            'group_state' => GroupState::RemovalFailed,
            'removal_error' => self::NO_RESPONSE,
            'removal_retry_at' => now()->addMinutes(self::RETRY_AFTER_OUTAGE_MINUTES),
        ]);
        EventLog::record(EventType::RemovalFailed, Actor::Bot, $membership, data: [
            'error' => 'Telegram was unavailable: '.Str::limit((string) $exception?->getMessage(), 150),
        ]);
    }

    private function refused(Membership $membership, TelegramException $e): void
    {
        // R11: Telegram never lets a bot remove an admin or the owner, so retrying is pointless.
        $adminOrOwner = str_contains($e->description, 'administrator') || str_contains($e->description, 'chat owner');

        $membership->update([
            'group_state' => GroupState::RemovalFailed,
            'removal_error' => $adminOrOwner ? self::GROUP_ADMIN : self::REFUSED,
            'removal_retry_at' => $adminOrOwner ? null : now()->addMinutes(self::RETRY_AFTER_REFUSAL_MINUTES),
            'is_group_admin' => $adminOrOwner || $membership->is_group_admin,
        ]);
        EventLog::record(EventType::RemovalFailed, Actor::Bot, $membership, data: ['error' => 'Telegram refused: '.$e->description]);
    }
}
