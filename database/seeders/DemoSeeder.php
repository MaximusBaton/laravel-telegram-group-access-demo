<?php

namespace Database\Seeders;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Jobs\RemoveFromGroup;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipReminder;
use App\Models\Plan;
use App\Models\SimulatedChatMember;
use App\Models\SimulatedUser;
use App\Models\User;
use App\Simulator\DemoCodes;
use App\Simulator\Personas;
use App\Simulator\SimulatedTelegram;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A fictional club for the demo: a known admin password and known codes, so never with a real bot.
 */
class DemoSeeder extends Seeder
{
    public const ADMIN_EMAIL = 'admin@example.com';

    public const ADMIN_PASSWORD = 'password';

    private Group $group;

    public function run(): void
    {
        if (config('telegram.driver') !== 'fake') {
            throw new RuntimeException('The demo seeder sets a known password and known codes. It runs only with TELEGRAM_DRIVER=fake.');
        }

        User::query()->create(['name' => 'Demo Admin', 'email' => self::ADMIN_EMAIL, 'password' => self::ADMIN_PASSWORD, 'is_admin' => true]);

        $this->group = Group::query()->create([
            'chat_id' => SimulatedTelegram::GROUP_CHAT_ID,
            'title' => 'Sample Members Club',
            'bot_status' => 'administrator',
            'can_invite_users' => true,
            'can_restrict_members' => true,
            'rights_checked_at' => now(),
        ]);

        $monthly = Plan::query()->create(['group_id' => $this->group->id, 'name' => '30 days', 'duration_days' => 30]);
        $trial = Plan::query()->create(['group_id' => $this->group->id, 'name' => '7-day trial', 'duration_days' => 7]);
        $lifetime = Plan::query()->create(['group_id' => $this->group->id, 'name' => 'Lifetime', 'duration_days' => null]);

        $this->codes($monthly, $trial);
        $this->people($monthly, $trial, $lifetime);

        foreach (array_keys(Personas::ALL) as $key) {
            Personas::user($key);
        }
    }

    private function codes(Plan $monthly, Plan $trial): void
    {
        // Known values for the README and the simulator: one to get in, one to come back.
        AccessCode::createForCode($monthly, DemoCodes::JOIN);
        AccessCode::createForCode($monthly, DemoCodes::RETURN);

        // A batch an admin might have made; their values were shown once and are not stored.
        foreach (range(1, 4) as $i) {
            AccessCode::createForCode($monthly, Str::random(16));
        }

        AccessCode::createForCode($trial, Str::random(16), maxUses: 10)->update(['used_count' => 3]);
        AccessCode::createForCode($trial, Str::random(16))->update(['revoked_at' => now()->subDays(4)]);
        AccessCode::createForCode($monthly, Str::random(16), expiresAt: now()->subDays(2));
    }

    private function people(Plan $monthly, Plan $trial, Plan $lifetime): void
    {
        // The group owner is in the group without access: owners are never managed by the bot.
        $this->telegramUser(5100000010, 'Martin', 'Keller', 'creator');

        $this->person(5100000013, 'Sofia', 'Rossi', 'member', $monthly, [
            'starts_at' => now()->subDays(12), 'ends_at' => now()->addDays(18),
        ], [[EventType::AccessGranted, 12], [EventType::JoinApproved, 12]]);

        $lucas = $this->person(5100000014, 'Lucas', 'Martin', 'member', $monthly, [
            'starts_at' => now()->subDays(28)->subHours(18), 'ends_at' => now()->addDays(2)->addHours(6),
        ], [[EventType::AccessGranted, 28], [EventType::JoinApproved, 28], [EventType::ReminderSent, 0]]);
        $this->reminder($lucas, ReminderKind::ThreeDays, ReminderStatus::Sent);

        $olivia = $this->person(5100000015, 'Olivia', 'Brown', 'member', $trial, [
            'starts_at' => now()->subDays(6)->subHours(4), 'ends_at' => now()->addHours(20),
        ], [[EventType::AccessGranted, 6], [EventType::JoinApproved, 6], [EventType::ReminderSent, 2]]);
        $this->reminder($olivia, ReminderKind::ThreeDays, ReminderStatus::Sent);

        $this->person(5100000016, 'Noah', 'Silva', 'member', $lifetime, [
            'starts_at' => now()->subDays(40), 'ends_at' => null,
        ], [[EventType::AccessGranted, 40], [EventType::JoinApproved, 40]]);

        // R13: left on her own; access stays until it ends.
        $this->person(5100000019, 'Chloe', 'Dubois', 'left', $monthly, [
            'starts_at' => now()->subDays(19), 'ends_at' => now()->addDays(11), 'group_state' => GroupState::Left,
        ], [[EventType::AccessGranted, 19], [EventType::JoinApproved, 19], [EventType::MemberLeft, 3]]);

        // R07: blocked the bot, so the reminder could not be delivered.
        $ethan = $this->person(5100000020, 'Ethan', 'Clark', 'member', $monthly, [
            'starts_at' => now()->subDays(27)->subHours(20), 'ends_at' => now()->addDays(2)->addHours(4),
        ], [[EventType::AccessGranted, 28], [EventType::JoinApproved, 28], [EventType::BotBlocked, 9], [EventType::ReminderUndeliverable, 0]], canMessage: false);
        $this->reminder($ethan, ReminderKind::ThreeDays, ReminderStatus::Undeliverable);

        $this->person(5100000021, 'Isabella', 'Lopez', null, $trial, [
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(6), 'group_state' => GroupState::NotJoined,
        ], [[EventType::AccessGranted, 1]]);

        $this->person(5100000017, 'Mia', 'Novak', 'left', $monthly, [
            'starts_at' => now()->subDays(35), 'ends_at' => now()->subDays(5),
            'status' => MembershipStatus::Expired, 'group_state' => GroupState::Left,
        ], [[EventType::AccessGranted, 35], [EventType::JoinApproved, 35], [EventType::AccessExpired, 5], [EventType::MemberRemoved, 5]]);

        $this->person(5100000018, 'Leo', 'Costa', 'left', $trial, [
            'starts_at' => now()->subDays(10), 'ends_at' => now()->subDays(3),
            'status' => MembershipStatus::Revoked, 'group_state' => GroupState::Left,
        ], [[EventType::AccessGranted, 10], [EventType::JoinApproved, 10], [EventType::AccessRevoked, 8], [EventType::MemberRemoved, 8]]);

        // R11: an admin of the group cannot be removed by the bot.
        $this->person(5100000011, 'Emma', 'Fischer', 'administrator', $monthly, [
            'starts_at' => now()->subDays(32), 'ends_at' => now()->subDays(2),
            'status' => MembershipStatus::Expired, 'group_state' => GroupState::RemovalFailed, 'is_group_admin' => true,
            'removal_error' => 'This person is an admin or the owner of the group. Remove their admin rights in Telegram, then retry.',
        ], [[EventType::AccessGranted, 32], [EventType::JoinApproved, 32], [EventType::AccessExpired, 2], [EventType::RemovalFailed, 2]]);

        // R09: Telegram was down; the scheduler tries again later.
        $this->person(5100000022, 'Ava', 'Jensen', 'member', $trial, [
            'starts_at' => now()->subDays(8), 'ends_at' => now()->subDay(),
            'status' => MembershipStatus::Expired, 'group_state' => GroupState::RemovalFailed,
            'removal_error' => 'Telegram was unavailable: Telegram unbanChatMember failed (502): HTTP 502',
            'removal_retry_at' => now()->addMinutes(RemoveFromGroup::RETRY_AFTER_OUTAGE_MINUTES),
        ], [[EventType::AccessGranted, 8], [EventType::JoinApproved, 8], [EventType::AccessExpired, 1], [EventType::RemovalFailed, 1]]);

        // R12: added by an admin, around the bot.
        $this->person(5100000012, 'Daniel', 'Weber', 'member', null, [
            'status' => MembershipStatus::None,
        ], [[EventType::UnlistedMemberJoined, 4]]);

        // Asked to join with a forwarded link, without access.
        $member = $this->member(5100000023, 'Jonas', 'Berg', null);
        $this->event(EventType::JoinDeclined, 7, member: $member);
    }

    /**
     * @param  array<string, mixed>  $membership
     * @param  list<array{0: EventType, 1: int}>  $events  type and days ago
     */
    private function person(int $telegramId, string $first, string $last, ?string $chatStatus, ?Plan $plan, array $membership, array $events, bool $canMessage = true): Membership
    {
        $member = $this->member($telegramId, $first, $last, $chatStatus, $canMessage);

        $membership = Membership::query()->create($membership + [
            'member_id' => $member->id,
            'group_id' => $this->group->id,
            'plan_id' => $plan?->id,
            'status' => MembershipStatus::Active,
            'group_state' => GroupState::InGroup,
        ]);

        foreach ($events as [$type, $daysAgo]) {
            $this->event($type, $daysAgo, $membership, $member);
        }

        return $membership;
    }

    private function member(int $telegramId, string $first, string $last, ?string $chatStatus, bool $canMessage = true): Member
    {
        $this->telegramUser($telegramId, $first, $last, $chatStatus, ! $canMessage);

        return Member::query()->create([
            'telegram_id' => $telegramId,
            'first_name' => $first,
            'last_name' => $last,
            'username' => strtolower($first.'_'.$last[0]),
            'can_message' => $canMessage,
        ]);
    }

    private function telegramUser(int $id, string $first, string $last, ?string $chatStatus, bool $blockedBot = false): void
    {
        SimulatedUser::query()->create([
            'id' => $id,
            'first_name' => $first,
            'last_name' => $last,
            'username' => strtolower($first.'_'.$last[0]),
            'has_blocked_bot' => $blockedBot,
        ]);

        if ($chatStatus !== null) {
            SimulatedChatMember::query()->create(['chat_id' => $this->group->chat_id, 'user_id' => $id, 'status' => $chatStatus]);
        }
    }

    private function reminder(Membership $membership, ReminderKind $kind, ReminderStatus $status): void
    {
        MembershipReminder::query()->create([
            'membership_id' => $membership->id,
            'kind' => $kind,
            'ends_at' => $membership->ends_at,
            'status' => $status,
        ]);
    }

    private function event(EventType $type, int $daysAgo, ?Membership $membership = null, ?Member $member = null): void
    {
        $at = $daysAgo === 0 ? now()->subHours(2) : Carbon::now()->subDays($daysAgo)->setTime(random_int(8, 21), random_int(0, 59));

        EventLog::query()->forceCreate([
            'type' => $type,
            'actor' => Actor::Bot,
            'group_id' => $this->group->id,
            'member_id' => $member->id ?? $membership?->member_id,
            'membership_id' => $membership?->id,
            'created_at' => $at,
        ]);
    }
}
