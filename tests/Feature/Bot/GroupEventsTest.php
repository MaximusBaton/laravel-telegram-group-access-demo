<?php

namespace Tests\Feature\Bot;

use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BotTesting;
use Tests\TestCase;

class GroupEventsTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const ADMIN = 5200000001;

    private const DANIEL = 5100000004;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = Group::factory()->create();
    }

    public function test_r12_someone_added_around_the_bot_is_marked_and_not_removed(): void
    {
        $this->sendUpdate($this->chatMemberUpdate(1, $this->group->chat_id, self::ADMIN, self::DANIEL, 'left', 'member'));

        $membership = Membership::query()->sole();
        $this->assertSame(MembershipStatus::None, $membership->status);
        $this->assertSame(GroupState::InGroup, $membership->group_state);
        $this->assertTrue($membership->isNotOnTheList());
        $this->assertDatabaseHas('event_logs', ['type' => EventType::UnlistedMemberJoined->value, 'membership_id' => $membership->id]);

        $this->runCommand('access:process')->assertSuccessful();
        $this->assertCount(0, $this->botCalls('unbanChatMember'));
    }

    public function test_r12_the_owner_and_admins_are_never_marked_not_on_the_list(): void
    {
        $this->sendUpdate($this->chatMemberUpdate(20, $this->group->chat_id, self::ADMIN, self::ADMIN, 'left', 'creator'));
        $this->sendUpdate($this->chatMemberUpdate(21, $this->group->chat_id, self::ADMIN, self::DANIEL, 'left', 'administrator'));

        $this->assertDatabaseCount('memberships', 0);
        $this->assertDatabaseCount('event_logs', 0);
    }

    public function test_r12_an_admin_with_expired_access_is_not_marked(): void
    {
        $membership = Membership::factory()->for(Plan::factory()->for($this->group))
            ->for(Member::factory()->state(['telegram_id' => self::DANIEL]))
            ->state(['status' => MembershipStatus::Expired, 'ends_at' => now()->subDay(), 'group_state' => GroupState::Left])->create();

        $this->sendUpdate($this->chatMemberUpdate(22, $this->group->chat_id, self::ADMIN, self::DANIEL, 'left', 'administrator'));

        $membership->refresh();
        $this->assertTrue($membership->is_group_admin);
        $this->assertFalse($membership->isNotOnTheList());
        $this->assertDatabaseMissing('event_logs', ['type' => EventType::UnlistedMemberJoined->value]);
    }

    public function test_r12_an_admin_demoted_to_member_without_access_is_marked(): void
    {
        $this->sendUpdate($this->chatMemberUpdate(23, $this->group->chat_id, self::ADMIN, self::DANIEL, 'administrator', 'member'));

        $this->assertTrue(Membership::query()->sole()->isNotOnTheList());
    }

    public function test_r12_bots_added_to_the_group_are_ignored(): void
    {
        $update = $this->chatMemberUpdate(24, $this->group->chat_id, self::ADMIN, 5300000001, 'left', 'member');
        $update['chat_member']['new_chat_member']['user']['is_bot'] = true;

        $this->sendUpdate($update);

        $this->assertDatabaseCount('members', 0);
        $this->assertDatabaseCount('memberships', 0);
    }

    public function test_r13_leaving_keeps_access_and_the_person_can_come_back(): void
    {
        $membership = Membership::factory()->for(Plan::factory()->for($this->group))
            ->for(Member::factory()->state(['telegram_id' => self::DANIEL]))->create();

        $this->sendUpdate($this->chatMemberUpdate(2, $this->group->chat_id, self::DANIEL, self::DANIEL, 'member', 'left'));

        $membership->refresh();
        $this->assertSame(GroupState::Left, $membership->group_state);
        $this->assertTrue($membership->isActive());
        $this->assertDatabaseHas('event_logs', ['type' => EventType::MemberLeft->value]);

        $this->sendUpdate($this->joinRequest($this->group->chat_id, $this->user(self::DANIEL, 'Daniel')));
        $this->assertCount(1, $this->botCalls('approveChatJoinRequest'));
        $this->assertSame(GroupState::InGroup, $membership->refresh()->group_state);
    }

    public function test_joining_with_access_is_logged_once(): void
    {
        $membership = Membership::factory()->for(Plan::factory()->for($this->group))
            ->for(Member::factory()->state(['telegram_id' => self::DANIEL]))
            ->inGroupState(GroupState::NotJoined)->create();

        $this->sendUpdate($this->chatMemberUpdate(3, $this->group->chat_id, 7000000001, self::DANIEL, 'left', 'member'));
        $this->sendUpdate($this->chatMemberUpdate(4, $this->group->chat_id, 7000000001, self::DANIEL, 'member', 'member'));

        $this->assertSame(GroupState::InGroup, $membership->refresh()->group_state);
        $this->assertDatabaseCount('event_logs', 1);
        $this->assertDatabaseHas('event_logs', ['type' => EventType::MemberJoined->value]);
    }

    public function test_r10_the_bot_losing_its_rights_is_recorded_with_what_to_give_back(): void
    {
        $this->sendUpdate([
            'update_id' => 10,
            'my_chat_member' => [
                'chat' => ['id' => $this->group->chat_id, 'title' => 'Sample Members Club', 'type' => 'supergroup'],
                'from' => $this->user(self::ADMIN, 'Martin'),
                'date' => 1765540800,
                'old_chat_member' => ['user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Bot'], 'status' => 'administrator', 'can_invite_users' => true, 'can_restrict_members' => true],
                'new_chat_member' => [
                    'user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Bot'],
                    'status' => 'administrator',
                    'can_be_edited' => false,
                    'is_anonymous' => false,
                    'can_manage_chat' => true,
                    'can_delete_messages' => false,
                    'can_manage_video_chats' => false,
                    'can_restrict_members' => false,
                    'can_promote_members' => false,
                    'can_change_info' => false,
                    'can_invite_users' => true,
                ],
            ],
        ]);

        $this->group->refresh();
        $this->assertFalse($this->group->can_restrict_members);
        $this->assertTrue($this->group->can_invite_users);
        $this->assertSame(['can_restrict_members'], $this->group->missingRights());
        $this->assertDatabaseHas('event_logs', ['type' => EventType::BotRightsChanged->value, 'group_id' => $this->group->id]);
    }

    public function test_r10_the_bot_removed_from_the_group(): void
    {
        $this->sendUpdate([
            'update_id' => 11,
            'my_chat_member' => [
                'chat' => ['id' => $this->group->chat_id, 'title' => 'Sample Members Club', 'type' => 'supergroup'],
                'from' => $this->user(self::ADMIN, 'Martin'),
                'date' => 1765540800,
                'old_chat_member' => ['user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Bot'], 'status' => 'administrator'],
                'new_chat_member' => ['user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Bot'], 'status' => 'kicked', 'until_date' => 0],
            ],
        ]);

        $this->group->refresh();
        $this->assertSame('kicked', $this->group->bot_status);
        $this->assertNull($this->group->invite_link);
        $this->assertSame(['administrator', 'can_invite_users', 'can_restrict_members'], $this->group->missingRights());
    }

    public function test_r14_the_new_chat_id_is_saved_when_a_group_becomes_a_supergroup(): void
    {
        $group = Group::factory()->create(['chat_id' => -4123456789]);

        $this->sendUpdate([
            'update_id' => 12,
            'message' => [
                'message_id' => 77,
                'from' => $this->user(self::ADMIN, 'Martin'),
                'chat' => ['id' => -4123456789, 'title' => 'Sample Members Club', 'type' => 'group'],
                'date' => 1765540800,
                'migrate_to_chat_id' => -1004123456789,
            ],
        ]);

        $group->refresh();
        $this->assertSame(-1004123456789, $group->chat_id);
        $this->assertNull($group->invite_link);
        $this->assertDatabaseHas('event_logs', ['type' => EventType::GroupMigrated->value, 'group_id' => $group->id]);
        $this->assertDatabaseCount('fake_bot_calls', 0);
    }

    public function test_r14_the_first_message_of_the_new_supergroup_works_too(): void
    {
        $group = Group::factory()->create(['chat_id' => -4123456789]);

        $this->sendUpdate([
            'update_id' => 13,
            'message' => [
                'message_id' => 1,
                'from' => $this->user(self::ADMIN, 'Martin'),
                'chat' => ['id' => -1004123456789, 'title' => 'Sample Members Club', 'type' => 'supergroup'],
                'date' => 1765540800,
                'migrate_from_chat_id' => -4123456789,
            ],
        ]);

        $this->assertSame(-1004123456789, $group->refresh()->chat_id);
    }
}
