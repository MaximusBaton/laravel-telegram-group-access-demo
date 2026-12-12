<?php

namespace Tests\Feature\Admin;

use App\Access\GroupConnector;
use App\Access\GroupNotSupported;
use App\Enums\EventType;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\User;
use App\Telegram\BotApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class GroupConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = -1001000000777;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    /**
     * @param  array<string, mixed>  $chat
     * @param  array<string, mixed>  $botMember
     */
    private function telegram(array $chat, array $botMember = ['status' => 'administrator', 'can_invite_users' => true, 'can_restrict_members' => true]): void
    {
        $this->mock(BotApi::class, function (MockInterface $mock) use ($chat, $botMember) {
            $mock->shouldReceive('getChat')->andReturn($chat);
            $mock->shouldReceive('getMe')->andReturn(['id' => 42, 'is_bot' => true]);
            $mock->shouldReceive('getChatMember')->with(self::CHAT_ID, 42)->andReturn($botMember);
        });
    }

    public function test_a_group_is_connected_with_its_title_and_rights(): void
    {
        $this->telegram(['id' => self::CHAT_ID, 'type' => 'supergroup', 'title' => 'Book Club']);

        $group = app(GroupConnector::class)->connect(self::CHAT_ID, $this->admin);

        $this->assertSame('Book Club', $group->title);
        $this->assertSame([], $group->missingRights());
        $this->assertNotNull($group->rights_checked_at);
        $this->assertTrue(EventLog::query()->where('type', EventType::GroupConnected)->where('group_id', $group->id)->exists());
    }

    public function test_connecting_again_updates_the_same_group(): void
    {
        Group::factory()->create(['chat_id' => self::CHAT_ID, 'title' => 'Old title']);
        $this->telegram(['id' => self::CHAT_ID, 'type' => 'supergroup', 'title' => 'New title']);

        app(GroupConnector::class)->connect(self::CHAT_ID, $this->admin);

        $this->assertSame('New title', Group::query()->sole()->title);
    }

    public function test_a_private_chat_or_a_channel_is_not_a_group(): void
    {
        $this->telegram(['id' => self::CHAT_ID, 'type' => 'channel', 'title' => 'News']);

        $this->expectException(GroupNotSupported::class);
        $this->expectExceptionMessage(GroupConnector::NOT_A_GROUP);

        try {
            app(GroupConnector::class)->connect(self::CHAT_ID, $this->admin);
        } finally {
            $this->assertDatabaseCount('groups', 0);
        }
    }

    public function test_a_basic_group_is_not_connected_the_bot_needs_a_supergroup(): void
    {
        $this->telegram(['id' => -4123456789, 'type' => 'group', 'title' => 'Book Club']);

        try {
            app(GroupConnector::class)->connect(-4123456789, $this->admin);
            $this->fail('A basic group was connected.');
        } catch (GroupNotSupported $e) {
            $this->assertStringContainsString('the bot needs a supergroup', $e->getMessage());
            $this->assertStringContainsString('works only in supergroups', $e->getMessage());
        }

        $this->assertDatabaseCount('groups', 0);
        $this->assertDatabaseCount('event_logs', 0);
    }

    public function test_r10_missing_rights_are_listed(): void
    {
        $this->telegram(['id' => self::CHAT_ID, 'type' => 'supergroup', 'title' => 'Book Club'],
            ['status' => 'administrator', 'can_invite_users' => true, 'can_restrict_members' => false]);

        $group = app(GroupConnector::class)->connect(self::CHAT_ID, $this->admin);

        $this->assertSame(['can_restrict_members'], $group->missingRights());
    }

    public function test_r10_a_bot_that_is_only_a_member_has_no_rights(): void
    {
        $this->telegram(['id' => self::CHAT_ID, 'type' => 'supergroup', 'title' => 'Book Club'],
            ['status' => 'member', 'can_invite_users' => true, 'can_restrict_members' => true]);

        $group = app(GroupConnector::class)->connect(self::CHAT_ID, $this->admin);

        $this->assertSame(['administrator', 'can_invite_users', 'can_restrict_members'], $group->missingRights());
    }
}
