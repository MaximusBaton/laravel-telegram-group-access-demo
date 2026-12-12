<?php

namespace Tests\Feature\Admin;

use App\Access\ErasureBlocked;
use App\Access\PersonalDataEraser;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\SimulatedChatMember;
use App\Models\SimulatedUser;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Telegram\BotApi;
use App\Telegram\Exceptions\TelegramUnavailableException;
use App\Telegram\UpdateInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\Support\BotTesting;
use Tests\TestCase;

class PersonalDataErasureTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const SOFIA = 5200000001;

    private User $admin;

    private Group $group;

    private Member $sofia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->group = Group::factory()->create(['chat_id' => -1001000000001]);
        $this->sofia = Member::factory()->create([
            'telegram_id' => self::SOFIA, 'first_name' => 'Sofia', 'last_name' => 'Rossi', 'username' => 'sofia_r', 'can_message' => true,
        ]);

        // Sofia is a simulated person in the group: removing her makes "Telegram" send a "left" update to the webhook.
        SimulatedUser::query()->create(['id' => self::SOFIA, 'first_name' => 'Sofia', 'last_name' => 'Rossi', 'username' => 'sofia_r']);
        SimulatedChatMember::query()->create(['chat_id' => $this->group->chat_id, 'user_id' => self::SOFIA, 'status' => 'member']);
        Http::fake(['app:8000/api/telegram/webhook' => function (Request $request) {
            app(UpdateInbox::class)->receive($request->data());

            return Http::response(['ok' => true]);
        }]);
    }

    private function membership(): Membership
    {
        return Membership::factory()->for($this->sofia)->for(Plan::factory()->for($this->group))->create();
    }

    public function test_erasure_ends_access_removes_the_person_and_forgets_who_they_were(): void
    {
        $membership = $this->membership();
        $this->say(self::SOFIA, '/status', 'Sofia');
        $this->assertDatabaseHas('telegram_updates', ['from_id' => self::SOFIA]);

        app(PersonalDataEraser::class)->erase($this->sofia, $this->admin);

        $this->sofia->refresh();
        $this->assertNull($this->sofia->telegram_id);
        $this->assertNull($this->sofia->first_name);
        $this->assertNull($this->sofia->last_name);
        $this->assertNull($this->sofia->username);
        $this->assertFalse($this->sofia->can_message);
        $this->assertNotNull($this->sofia->erased_at);
        $this->assertSame('Erased member #'.$this->sofia->id, $this->sofia->displayName());

        $membership->refresh();
        $this->assertSame(MembershipStatus::Revoked, $membership->status);
        $this->assertSame(GroupState::Left, $membership->group_state);
        $this->assertSame(['chat_id' => $this->group->chat_id, 'user_id' => self::SOFIA], $this->botCalls('unbanChatMember')->sole()->params);
        $this->assertTrue(EventLog::query()->where('type', EventType::PersonalDataErased)->where('member_id', $this->sofia->id)->exists());
    }

    public function test_no_stored_update_of_the_person_is_left_and_a_late_one_does_not_bring_them_back(): void
    {
        $membership = $this->membership();
        $this->say(self::SOFIA, '/status', 'Sofia');

        app(PersonalDataEraser::class)->erase($this->sofia, $this->admin);

        $this->assertDatabaseCount('telegram_updates', 0);

        // Real Telegram sends the "left" update a moment later, when the ID is already gone.
        $this->sendUpdate($this->chatMemberUpdate(900, $this->group->chat_id, self::SOFIA, self::SOFIA, 'member', 'left'));

        $this->assertSame(1, Member::query()->count());
        $this->assertNull($this->sofia->refresh()->telegram_id);
        $this->assertSame(GroupState::Left, $membership->refresh()->group_state);

        // The stored copy of that update has neither her name nor her ID.
        $stored = TelegramUpdate::query()->sole();
        $this->assertNull($stored->from_id);
        $this->assertNull($stored->subject_id);
        $this->assertStringNotContainsString((string) self::SOFIA, (string) json_encode($stored->payload));
        $this->assertSame(['erased' => true], $stored->payload['chat_member']['new_chat_member']['user']);
        $this->assertSame('left', $stored->payload['chat_member']['new_chat_member']['status']);
    }

    public function test_updates_about_people_the_bot_knows_are_kept_whole(): void
    {
        $this->membership();

        $this->sendUpdate($this->chatMemberUpdate(901, $this->group->chat_id, self::SOFIA, self::SOFIA, 'member', 'left'));

        $stored = TelegramUpdate::query()->sole();
        $this->assertSame(self::SOFIA, $stored->subject_id);
        $this->assertSame(self::SOFIA, $stored->payload['chat_member']['new_chat_member']['user']['id']);
    }

    public function test_expired_access_is_kept_as_history_without_the_name(): void
    {
        $membership = $this->membership();
        $membership->update(['status' => MembershipStatus::Expired, 'ends_at' => now()->subDay(), 'group_state' => GroupState::Left]);

        app(PersonalDataEraser::class)->erase($this->sofia, $this->admin);

        $this->assertSame(MembershipStatus::Expired, $membership->refresh()->status);
        $this->assertCount(0, $this->botCalls('unbanChatMember'));
        $this->assertNull($this->sofia->refresh()->telegram_id);
    }

    public function test_a_group_admin_is_not_erased(): void
    {
        $this->membership()->update(['is_group_admin' => true]);

        $this->expectException(ErasureBlocked::class);
        $this->expectExceptionMessage('Remove their admin rights in Telegram first.');

        try {
            app(PersonalDataEraser::class)->erase($this->sofia, $this->admin);
        } finally {
            $this->assertSame(self::SOFIA, $this->sofia->refresh()->telegram_id);
        }
    }

    public function test_nothing_is_erased_when_telegram_cannot_remove_the_person(): void
    {
        $membership = $this->membership();
        $this->mock(BotApi::class, fn (MockInterface $mock) => $mock->shouldReceive('unbanChatMember')
            ->andThrow(new TelegramUnavailableException('unbanChatMember', 0, 'Connection timed out')));

        try {
            app(PersonalDataEraser::class)->erase($this->sofia, $this->admin);
            $this->fail('The erasure went on.');
        } catch (ErasureBlocked $e) {
            $this->assertStringContainsString('Nothing was erased', $e->getMessage());
        }

        $this->assertSame('Sofia', $this->sofia->refresh()->first_name);
        $this->assertSame(GroupState::InGroup, $membership->refresh()->group_state);
    }
}
