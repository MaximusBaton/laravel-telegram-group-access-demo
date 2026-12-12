<?php

namespace Tests\Feature\Bot;

use App\Access\CodeRedeemer;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Jobs\RemoveFromGroup;
use App\Jobs\SendReminder;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\MembershipReminder;
use App\Models\Plan;
use App\Telegram\BotApi;
use App\Telegram\BotMessages;
use App\Telegram\HttpBotApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\BotTesting;
use Tests\TestCase;

class ScheduledTasksTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const ANNA = 5100000001;

    private Group $group;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->group = Group::factory()->create();
        $this->plan = Plan::factory()->for($this->group)->create();
    }

    private function membership(string $endsIn, GroupState $state = GroupState::InGroup, bool $canMessage = true): Membership
    {
        return Membership::factory()->for($this->plan)
            ->for(Member::factory()->state(['telegram_id' => self::ANNA, 'can_message' => $canMessage]))
            ->state(['ends_at' => now()->add($endsIn), 'group_state' => $state])
            ->create();
    }

    private function process(): void
    {
        $this->runCommand('access:process')->assertSuccessful();
    }

    private function useRealApiAndDatabaseQueue(): void
    {
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        config(['queue.default' => 'database']);
    }

    private function work(): void
    {
        $this->runCommand('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();
    }

    public function test_expired_access_is_closed_the_person_removed_and_told(): void
    {
        $membership = $this->membership('-1 minute');

        $this->process();

        $membership->refresh();
        $this->assertSame(MembershipStatus::Expired, $membership->status);
        $this->assertSame(GroupState::Left, $membership->group_state);
        $this->assertSame(['chat_id' => $this->group->chat_id, 'user_id' => self::ANNA], $this->botCalls('unbanChatMember')->sole()->params);
        $this->assertSame(BotMessages::accessEnded($this->group), $this->lastMessageTo(self::ANNA));
        $this->assertDatabaseHas('event_logs', ['type' => EventType::AccessExpired->value]);
        $this->assertDatabaseHas('event_logs', ['type' => EventType::MemberRemoved->value]);
    }

    public function test_someone_who_already_left_is_not_removed_again(): void
    {
        $membership = $this->membership('-1 minute', GroupState::Left);

        $this->process();

        $this->assertSame(MembershipStatus::Expired, $membership->refresh()->status);
        $this->assertCount(0, $this->botCalls('unbanChatMember'));
    }

    public function test_lifetime_access_never_expires_or_gets_reminders(): void
    {
        $membership = Membership::factory()->for($this->plan)->lifetime()->create();

        $this->travel(3650)->days();
        $this->process();

        $this->assertTrue($membership->refresh()->isActive());
        $this->assertDatabaseCount('membership_reminders', 0);
    }

    public function test_r06_access_renewed_after_the_removal_was_queued_means_nobody_is_removed(): void
    {
        $this->useRealApiAndDatabaseQueue();
        Http::fake(['*/unbanChatMember' => Http::response(['ok' => true, 'result' => true])]);
        $membership = $this->membership('-1 minute');
        $member = $membership->member;

        $this->process();
        $this->assertSame(MembershipStatus::Expired, $membership->refresh()->status);
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%RemoveFromGroup%')->count());

        // A second before the queued removal runs, Anna redeems a new code.
        AccessCode::createForCode($this->plan, 'JUST-IN-TIME');
        app(CodeRedeemer::class)->redeem($member, 'JUST-IN-TIME');

        Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

        while (DB::table('jobs')->exists()) {
            $this->work();
        }

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/unbanChatMember'));
        $membership->refresh();
        $this->assertTrue($membership->isActive());
        $this->assertSame(GroupState::InGroup, $membership->group_state);
    }

    public function test_r06_the_removal_job_reads_the_membership_again_instead_of_trusting_the_queue(): void
    {
        $membership = $this->membership('-1 minute');
        $membership->update(['status' => MembershipStatus::Expired]);
        $job = new RemoveFromGroup($membership->id);

        // Extended between queueing and running.
        $membership->update(['status' => MembershipStatus::Active, 'ends_at' => now()->addDays(30)]);
        $job->handle(app(BotApi::class));

        $this->assertCount(0, $this->botCalls('unbanChatMember'));
    }

    public function test_r07_a_person_who_blocked_the_bot_gets_no_retries_but_is_still_removed(): void
    {
        $membership = $this->membership('+2 days 12 hours', canMessage: false);

        $this->process();
        $this->process();

        $reminder = MembershipReminder::query()->sole();
        $this->assertSame(ReminderStatus::Undeliverable, $reminder->status);
        $this->assertCount(0, $this->botCalls('sendMessage'));
        $this->assertDatabaseCount('event_logs', 1);
        $this->assertDatabaseHas('event_logs', ['type' => EventType::ReminderUndeliverable->value]);

        $this->travel(3)->days();
        $this->process();

        $this->assertSame(GroupState::Left, $membership->refresh()->group_state);
        $this->assertCount(1, $this->botCalls('unbanChatMember'));
        $this->assertCount(0, $this->botCalls('sendMessage'));
    }

    public function test_r07_a_403_while_sending_a_reminder_marks_it_undeliverable(): void
    {
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        Http::fake(['*/sendMessage' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
        $membership = $this->membership('+2 days 12 hours');

        $this->process();

        $this->assertSame(ReminderStatus::Undeliverable, MembershipReminder::query()->sole()->status);
        $this->assertFalse($membership->member->refresh()->can_message);
        Http::assertSentCount(1);
    }

    public function test_r09_telegram_down_during_removal_is_retried_then_shown_and_retried_by_the_scheduler(): void
    {
        $this->useRealApiAndDatabaseQueue();
        Http::fake([
            // Three failures (one job, three tries), then Telegram is back.
            '*/unbanChatMember' => Http::sequence()
                ->push('Bad Gateway', 502)
                ->push('Bad Gateway', 502)
                ->push('Bad Gateway', 502)
                ->push(['ok' => true, 'result' => true]),
        ]);
        $membership = $this->membership('-1 minute', canMessage: false);

        $this->process();
        $this->work();
        $this->travel(11)->seconds();
        $this->work();
        $this->travel(61)->seconds();
        $this->work();

        Http::assertSentCount(3);
        $membership->refresh();
        $this->assertSame(GroupState::RemovalFailed, $membership->group_state);
        // Plain words for the admin panel; the details are in the event log.
        $this->assertSame(RemoveFromGroup::NO_RESPONSE, $membership->removal_error);
        $this->assertStringStartsWith('Telegram was unavailable', (string) EventLog::query()->where('type', EventType::RemovalFailed)->sole()->data['error']);
        $this->assertTrue($membership->removal_retry_at?->equalTo(now()->addMinutes(RemoveFromGroup::RETRY_AFTER_OUTAGE_MINUTES)));
        $this->assertDatabaseHas('event_logs', ['type' => EventType::RemovalFailed->value]);

        // The next scheduler run after the pause tries again, and Telegram is back.
        $this->process();
        $this->assertDatabaseCount('jobs', 0);
        $this->travel(RemoveFromGroup::RETRY_AFTER_OUTAGE_MINUTES)->minutes();
        $this->process();
        $this->process();
        $this->assertDatabaseCount('jobs', 1);
        $this->work();

        $membership->refresh();
        $this->assertSame(GroupState::Left, $membership->group_state);
        $this->assertNull($membership->removal_error);
    }

    public function test_r11_an_admin_cannot_be_removed_and_is_not_retried_forever(): void
    {
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        Http::fake(['*/unbanChatMember' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: user is an administrator of the chat'], 400)]);
        $membership = $this->membership('-1 minute', canMessage: false);

        $this->process();

        $membership->refresh();
        $this->assertSame(GroupState::RemovalFailed, $membership->group_state);
        $this->assertSame(RemoveFromGroup::GROUP_ADMIN, $membership->removal_error);
        $this->assertSame('Telegram refused: Bad Request: user is an administrator of the chat', EventLog::query()->where('type', EventType::RemovalFailed)->sole()->data['error']);
        $this->assertNull($membership->removal_retry_at);
        $this->assertTrue($membership->is_group_admin);
        $this->assertFalse($membership->isNotOnTheList());

        $this->travel(1)->days();
        $this->process();
        Http::assertSentCount(1);
    }

    public function test_r11_the_group_owner_cannot_be_removed_either(): void
    {
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        Http::fake(['*/unbanChatMember' => Http::response(['ok' => false, 'error_code' => 400, 'description' => "Bad Request: can't remove chat owner"], 400)]);
        $membership = $this->membership('-1 minute', canMessage: false);

        $this->process();

        $this->assertNull($membership->refresh()->removal_retry_at);
        $this->assertSame(RemoveFromGroup::GROUP_ADMIN, $membership->removal_error);
    }

    public function test_r10_a_refusal_for_missing_rights_is_explained_and_retried_later(): void
    {
        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        Http::fake(['*/unbanChatMember' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: not enough rights to restrict/unrestrict chat member'], 400)]);
        $membership = $this->membership('-1 minute', canMessage: false);

        $this->process();

        $membership->refresh();
        $this->assertSame(RemoveFromGroup::REFUSED, $membership->removal_error);
        $this->assertTrue($membership->removal_retry_at?->equalTo(now()->addMinutes(RemoveFromGroup::RETRY_AFTER_REFUSAL_MINUTES)));
        $this->assertFalse($membership->is_group_admin);
        $this->assertStringContainsString('not enough rights', (string) EventLog::query()->where('type', EventType::RemovalFailed)->sole()->data['error']);
    }

    public function test_reminders_are_sent_3_days_and_1_day_before_the_end(): void
    {
        $endsAt = now()->addDays(10);
        $this->membership('+10 days');

        $this->process();
        $this->assertSame([], $this->messagesTo(self::ANNA));

        $this->travel(7)->days();
        $this->process();
        $this->assertSame([BotMessages::reminder($this->group, ReminderKind::ThreeDays, $endsAt)], $this->messagesTo(self::ANNA));

        $this->travel(2)->days();
        $this->process();
        $this->assertSame(BotMessages::reminder($this->group, ReminderKind::OneDay, $endsAt), $this->lastMessageTo(self::ANNA));
        $this->assertCount(2, $this->messagesTo(self::ANNA));
        $this->assertStringContainsString('ends in less than 24 hours, on '.$endsAt->format('j M Y, H:i').' UTC', $this->lastMessageTo(self::ANNA));
    }

    public function test_r16_running_the_scheduler_twice_sends_one_reminder(): void
    {
        $this->membership('+2 days 12 hours');

        $this->process();
        $this->process();

        $this->assertCount(1, $this->messagesTo(self::ANNA));
        $this->assertSame(ReminderStatus::Sent, MembershipReminder::query()->sole()->status);
    }

    public function test_r16_after_a_day_of_downtime_only_the_reminder_that_still_makes_sense_is_sent(): void
    {
        // The scheduler was down while the "3 days left" moment passed.
        $this->membership('+20 hours');

        $this->process();

        $this->assertSame([BotMessages::reminder($this->group, ReminderKind::OneDay, now()->addHours(20))], $this->messagesTo(self::ANNA));
        $this->assertDatabaseMissing('membership_reminders', ['kind' => '3d']);
    }

    public function test_r16_access_that_ended_during_downtime_is_closed_without_late_reminders(): void
    {
        $membership = $this->membership('-1 day');

        $this->process();

        $this->assertSame(MembershipStatus::Expired, $membership->refresh()->status);
        $this->assertSame([BotMessages::accessEnded($this->group)], $this->messagesTo(self::ANNA));
        $this->assertDatabaseCount('membership_reminders', 0);
    }

    public function test_r16_a_queued_reminder_that_became_stale_is_not_sent(): void
    {
        $membership = $this->membership('+2 days 12 hours');
        $reminder = MembershipReminder::query()->create([
            'membership_id' => $membership->id, 'kind' => ReminderKind::ThreeDays, 'ends_at' => $membership->ends_at, 'status' => ReminderStatus::Pending,
        ]);

        // The queue was stuck until less than a day was left.
        $this->travel(2)->days();
        SendReminder::dispatchSync($reminder->id);

        $this->assertSame(ReminderStatus::Skipped, $reminder->refresh()->status);
        $this->assertSame([], $this->messagesTo(self::ANNA));
    }

    public function test_r16_a_reminder_for_an_end_date_that_was_extended_is_not_sent(): void
    {
        $membership = $this->membership('+2 days 12 hours');
        $reminder = MembershipReminder::query()->create([
            'membership_id' => $membership->id, 'kind' => ReminderKind::ThreeDays, 'ends_at' => $membership->ends_at, 'status' => ReminderStatus::Pending,
        ]);
        $membership->update(['ends_at' => now()->addDays(32)]);

        SendReminder::dispatchSync($reminder->id);

        $this->assertSame(ReminderStatus::Skipped, $reminder->refresh()->status);
        $this->assertSame([], $this->messagesTo(self::ANNA));
    }
}
