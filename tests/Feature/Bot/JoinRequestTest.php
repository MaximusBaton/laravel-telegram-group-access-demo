<?php

namespace Tests\Feature\Bot;

use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use App\Telegram\BotMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BotTesting;
use Tests\TestCase;

class JoinRequestTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const ANNA = 5100000001;

    private const ALEX = 5100000002;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = Group::factory()->create();
    }

    public function test_a_request_from_someone_with_access_is_approved(): void
    {
        $membership = Membership::factory()->for(Plan::factory()->for($this->group))
            ->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->inGroupState(GroupState::NotJoined)->create();

        $this->sendUpdate($this->joinRequest($this->group->chat_id, $this->user(self::ANNA)));

        $this->assertSame(['chat_id' => $this->group->chat_id, 'user_id' => self::ANNA], $this->botCalls('approveChatJoinRequest')->sole()->params);
        $this->assertSame(GroupState::InGroup, $membership->refresh()->group_state);
        $this->assertDatabaseHas('event_logs', ['type' => EventType::JoinApproved->value, 'membership_id' => $membership->id]);
    }

    public function test_r05_a_forwarded_link_does_not_let_someone_without_access_in(): void
    {
        // Anna has access and forwarded the link to Alex, who has none.
        Membership::factory()->for(Plan::factory()->for($this->group))
            ->for(Member::factory()->state(['telegram_id' => self::ANNA]))->create();

        $this->sendUpdate($this->joinRequest($this->group->chat_id, $this->user(self::ALEX, 'Alex')));

        $this->assertCount(0, $this->botCalls('approveChatJoinRequest'));
        $this->assertSame(['chat_id' => $this->group->chat_id, 'user_id' => self::ALEX], $this->botCalls('declineChatJoinRequest')->sole()->params);
        $alex = Member::query()->where('telegram_id', self::ALEX)->sole();
        $this->assertDatabaseHas('event_logs', ['type' => EventType::JoinDeclined->value, 'member_id' => $alex->id, 'group_id' => $this->group->id]);
        $this->assertSame(BotMessages::joinDeclined($this->group), $this->lastMessageTo(self::ALEX));
    }

    public function test_r05_expired_access_is_declined(): void
    {
        Membership::factory()->for(Plan::factory()->for($this->group))
            ->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->state(['status' => MembershipStatus::Expired, 'ends_at' => now()->subDay(), 'group_state' => GroupState::Left])->create();

        $this->sendUpdate($this->joinRequest($this->group->chat_id, $this->user(self::ANNA)));

        $this->assertCount(1, $this->botCalls('declineChatJoinRequest'));
        $this->assertCount(0, $this->botCalls('approveChatJoinRequest'));
    }

    public function test_r05_active_status_with_a_past_end_date_is_declined(): void
    {
        // The scheduler has not closed it yet, but the date is what counts.
        Membership::factory()->for(Plan::factory()->for($this->group))
            ->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->state(['ends_at' => now()->subMinute(), 'group_state' => GroupState::Left])->create();

        $this->sendUpdate($this->joinRequest($this->group->chat_id, $this->user(self::ANNA)));

        $this->assertCount(1, $this->botCalls('declineChatJoinRequest'));
    }

    public function test_a_request_to_a_group_the_bot_does_not_manage_is_declined(): void
    {
        $this->sendUpdate($this->joinRequest(-1009999999999, $this->user(self::ANNA)));

        $this->assertSame(-1009999999999, $this->botCalls('declineChatJoinRequest')->sole()->params['chat_id']);
    }
}
