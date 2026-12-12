<?php

namespace Tests\Feature\Bot;

use App\Access\CodeRedeemer;
use App\Access\RedeemOutcome;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BotTesting;
use Tests\TestCase;

class CodeRedemptionTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const ANNA = 5100000001;

    private const ALEX = 5100000002;

    private Group $group;

    private Plan $monthly;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->group = Group::factory()->create(['title' => 'Sample Members Club', 'invite_link' => 'https://t.me/+club']);
        $this->monthly = Plan::factory()->for($this->group)->days(30)->create();
    }

    private function membershipOf(int $telegramId): ?Membership
    {
        return Membership::query()->whereHas('member', fn ($query) => $query->where('telegram_id', $telegramId))->first();
    }

    public function test_start_link_with_a_code_grants_access_and_offers_the_join_button(): void
    {
        $code = AccessCode::createForCode($this->monthly, 'DEMO-JOIN-30');

        $this->say(self::ANNA, '/start DEMO-JOIN-30');

        $membership = $this->membershipOf(self::ANNA);
        $this->assertNotNull($membership);
        $this->assertSame(MembershipStatus::Active, $membership->status);
        $this->assertTrue($membership->ends_at?->equalTo(now()->addDays(30)));
        $this->assertSame(GroupState::NotJoined, $membership->group_state);
        $this->assertSame(1, $code->refresh()->used_count);

        $this->assertStringContainsString('is active until '.now()->addDays(30)->format('j M Y, H:i').' UTC', $this->lastMessageTo(self::ANNA));
        // MySQL JSON does not keep key order.
        $this->assertEquals(
            ['inline_keyboard' => [[['text' => 'Join the group', 'url' => 'https://t.me/+club']]]],
            $this->lastMarkupTo(self::ANNA),
        );
        $this->assertDatabaseHas('event_logs', ['type' => EventType::AccessGranted->value, 'membership_id' => $membership->id]);
    }

    public function test_a_code_sent_as_plain_text_works_too(): void
    {
        AccessCode::createForCode($this->monthly, 'DEMO-JOIN-30');

        $this->say(self::ANNA, 'DEMO-JOIN-30');

        $this->assertTrue($this->membershipOf(self::ANNA)?->isActive());
    }

    public function test_the_invite_link_is_created_with_join_requests_when_the_group_has_none(): void
    {
        $this->group->update(['invite_link' => null]);
        AccessCode::createForCode($this->monthly, 'DEMO-JOIN-30');

        $this->say(self::ANNA, '/start DEMO-JOIN-30');

        $call = $this->botCalls('createChatInviteLink')->sole();
        $this->assertTrue($call->params['creates_join_request']);
        $this->assertSame($call->params['invite_link'], $this->group->refresh()->invite_link);
    }

    public function test_r03_a_single_use_code_gives_access_to_one_person_only(): void
    {
        AccessCode::createForCode($this->monthly, 'ONE-TIME-CODE');

        $this->say(self::ANNA, '/start ONE-TIME-CODE');
        $this->say(self::ALEX, '/start ONE-TIME-CODE', 'Alex');

        $this->assertTrue($this->membershipOf(self::ANNA)?->isActive());
        $this->assertNull($this->membershipOf(self::ALEX));
        $this->assertSame('This code is not valid. Check it and try again.', $this->lastMessageTo(self::ALEX));
    }

    public function test_r03_the_use_is_counted_again_under_a_lock_not_from_a_stale_model(): void
    {
        // Both requests loaded the code while one use was left...
        $code = AccessCode::createForCode($this->monthly, 'ONE-TIME-CODE');
        $staleForAlex = AccessCode::query()->findOrFail($code->id);
        $anna = Member::factory()->create(['telegram_id' => self::ANNA]);
        $alex = Member::factory()->create(['telegram_id' => self::ALEX]);
        $redeemer = app(CodeRedeemer::class);

        // ...Anna's request commits first...
        $this->assertSame(RedeemOutcome::Granted, $redeemer->redeemAccessCode($anna, $code)->outcome);

        // ...so Alex's request, still holding a model that says "0 of 1 used", gets nothing.
        $this->assertSame(0, $staleForAlex->used_count);
        $this->assertSame(RedeemOutcome::Invalid, $redeemer->redeemAccessCode($alex, $staleForAlex)->outcome);
        $this->assertSame(1, $code->refresh()->used_count);
        $this->assertNull($this->membershipOf(self::ALEX));
    }

    public function test_r04_the_answer_is_the_same_for_unknown_revoked_used_and_expired_codes(): void
    {
        AccessCode::createForCode($this->monthly, 'REVOKED-CODE')->update(['revoked_at' => now()]);
        AccessCode::createForCode($this->monthly, 'USED-UP-CODE')->update(['used_count' => 1]);
        AccessCode::createForCode($this->monthly, 'EXPIRED-CODE', expiresAt: now()->subMinute());

        foreach (['UNKNOWN-CODE', 'REVOKED-CODE', 'USED-UP-CODE', 'EXPIRED-CODE'] as $attempt) {
            $this->say(self::ANNA, $attempt);
        }

        $this->assertSame(array_fill(0, 4, 'This code is not valid. Check it and try again.'), $this->messagesTo(self::ANNA));
        $this->assertNull($this->membershipOf(self::ANNA));
        $this->assertSame(4, EventLog::query()->where('type', EventType::CodeRejected)->count());
    }

    public function test_r04_guessing_is_limited_per_telegram_id(): void
    {
        AccessCode::createForCode($this->monthly, 'VALID-CODE-1');

        for ($i = 1; $i <= CodeRedeemer::MAX_FAILED_ATTEMPTS; $i++) {
            $this->say(self::ANNA, "WRONG-GUESS-{$i}");
        }

        // Even the right code is not checked any more.
        $this->say(self::ANNA, 'VALID-CODE-1');
        $this->assertSame('Too many attempts. Please try again in 10 min.', $this->lastMessageTo(self::ANNA));
        $this->assertNull($this->membershipOf(self::ANNA));

        // Someone else is not affected.
        $this->say(self::ALEX, 'VALID-CODE-1', 'Alex');
        $this->assertTrue($this->membershipOf(self::ALEX)?->isActive());

        // After the window the person can try again.
        $this->travel(CodeRedeemer::ATTEMPT_WINDOW_SECONDS + 1)->seconds();
        AccessCode::createForCode($this->monthly, 'VALID-CODE-2');
        $this->say(self::ANNA, 'VALID-CODE-2');
        $this->assertTrue($this->membershipOf(self::ANNA)?->isActive());
    }

    public function test_a_disabled_plan_does_not_accept_its_codes(): void
    {
        AccessCode::createForCode($this->monthly, 'DEMO-JOIN-30');
        $this->monthly->update(['is_active' => false]);

        $this->say(self::ANNA, 'DEMO-JOIN-30');

        $this->assertSame('This code is not valid. Check it and try again.', $this->lastMessageTo(self::ANNA));
    }

    public function test_r06_a_new_code_extends_from_the_current_end_date_not_from_today(): void
    {
        $membership = Membership::factory()->for($this->monthly)->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->endingIn('5 days')->create();
        AccessCode::createForCode($this->monthly, 'RENEWAL-CODE');

        $this->say(self::ANNA, 'RENEWAL-CODE');

        $this->assertTrue($membership->refresh()->ends_at?->equalTo(now()->addDays(35)));
        $this->assertStringContainsString('is extended until '.now()->addDays(35)->format('j M Y, H:i').' UTC', $this->lastMessageTo(self::ANNA));
        $this->assertStringContainsString('You are already in the group.', $this->lastMessageTo(self::ANNA));
    }

    public function test_a_code_after_expiry_starts_from_today(): void
    {
        $membership = Membership::factory()->for($this->monthly)->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->state(['status' => MembershipStatus::Expired, 'ends_at' => now()->subDays(3), 'group_state' => GroupState::Left])->create();
        AccessCode::createForCode($this->monthly, 'RETURN-CODE');

        $this->say(self::ANNA, 'RETURN-CODE');

        $membership->refresh();
        $this->assertSame(MembershipStatus::Active, $membership->status);
        $this->assertTrue($membership->ends_at?->equalTo(now()->addDays(30)));
        $this->assertNotNull($this->lastMarkupTo(self::ANNA));
    }

    public function test_a_shorter_code_does_not_cut_lifetime_access_and_is_not_used_up(): void
    {
        $lifetime = Plan::factory()->for($this->group)->lifetime()->create();
        $membership = Membership::factory()->for($lifetime)->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->lifetime()->create();
        $code = AccessCode::createForCode($this->monthly, 'MONTH-CODE');

        $this->say(self::ANNA, 'MONTH-CODE');

        $this->assertNull($membership->refresh()->ends_at);
        $this->assertSame($lifetime->id, $membership->plan_id);
        $this->assertSame(0, $code->refresh()->used_count);
        $this->assertSame(
            'You already have lifetime access to <b>Sample Members Club</b>, so this code was not used. You can pass it on to someone else.',
            $this->lastMessageTo(self::ANNA),
        );
    }

    public function test_a_lifetime_code_makes_limited_access_lifetime(): void
    {
        $lifetime = Plan::factory()->for($this->group)->lifetime()->create();
        $membership = Membership::factory()->for($this->monthly)->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->endingIn('5 days')->create();
        AccessCode::createForCode($lifetime, 'LIFETIME-CODE');

        $this->say(self::ANNA, 'LIFETIME-CODE');

        $membership->refresh();
        $this->assertNull($membership->ends_at);
        $this->assertTrue($membership->isActive());
        $this->assertSame($lifetime->id, $membership->plan_id);
        $this->assertStringContainsString('is now lifetime', $this->lastMessageTo(self::ANNA));
    }

    public function test_a_code_for_a_short_access_skips_reminders_that_would_be_due_at_once(): void
    {
        $twoDays = Plan::factory()->for($this->group)->days(2)->create();
        AccessCode::createForCode($twoDays, 'SHORT-CODE');

        $this->say(self::ANNA, 'SHORT-CODE');

        $this->assertDatabaseHas('membership_reminders', ['kind' => '3d', 'status' => 'skipped']);
        $this->assertDatabaseMissing('membership_reminders', ['kind' => '1d']);
    }
}
