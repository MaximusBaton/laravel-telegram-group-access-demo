<?php

namespace Tests\Feature\Simulator;

use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Jobs\RemoveFromGroup;
use App\Models\EventLog;
use App\Models\Member;
use App\Models\Membership;
use App\Models\User;
use App\Simulator\DemoCodes;
use App\Simulator\SimulatedTelegram;
use App\Telegram\BotMessages;
use App\Telegram\UpdateInbox;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SimulatorTest extends TestCase
{
    use RefreshDatabase;

    private const ANNA = 5100000001;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DemoSeeder::class);

        // The simulator posts to the webhook over HTTP; here the request is handed to the same inbox.
        Http::fake(['app:8000/api/telegram/webhook' => function (Request $request) {
            $this->assertSame('test-webhook-secret', $request->header('X-Telegram-Bot-Api-Secret-Token')[0] ?? null);
            app(UpdateInbox::class)->receive($request->data());

            return Http::response(['ok' => true]);
        }]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function act(string $action, string $persona, array $data = []): void
    {
        $this->postJson("/simulator/{$action}", ['persona' => $persona] + $data)->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $persona): array
    {
        /** @var array<string, mixed> */
        return $this->getJson('/simulator/state?persona='.$persona)->assertOk()->json();
    }

    private function joinButtonUrl(string $persona): string
    {
        $chat = $this->state($persona)['chat'];
        $buttons = array_merge(...array_map(fn (array $item) => $item['buttons'] ?? [], $chat));

        return (string) end($buttons)['url'];
    }

    private function anna(): Membership
    {
        return Membership::query()->whereHas('member', fn ($query) => $query->where('telegram_id', self::ANNA))->sole();
    }

    public function test_the_whole_path_code_join_expiry_removal_and_return(): void
    {
        // 1. Anna opens the link with the first code.
        $this->act('open-link', 'anna', ['url' => DemoCodes::link(DemoCodes::JOIN)]);
        $this->assertTrue($this->anna()->isActive());
        $this->assertSame(GroupState::NotJoined, $this->anna()->group_state);

        // 2. She taps "Join the group": a join request, approved, and she is in.
        $this->act('open-link', 'anna', ['url' => $this->joinButtonUrl('anna')]);
        $this->assertSame(GroupState::InGroup, $this->anna()->group_state);
        $this->assertTrue($this->state('anna')['group']['you_are_in']);

        // 3. Alex got the group link forwarded: declined.
        $this->act('open-link', 'alex', ['url' => $this->joinButtonUrl('anna')]);
        $this->assertFalse($this->state('alex')['group']['you_are_in']);
        $this->assertSame('bot', end($this->state('alex')['chat'])['from']);

        // 4. Fast-forward to the end: expired, removed from the group, told.
        $this->act('fast-forward', 'anna', ['to' => 'expired']);
        $this->assertSame(MembershipStatus::Expired, $this->anna()->status);
        $this->assertSame(GroupState::Left, $this->anna()->group_state);
        $this->assertFalse($this->state('anna')['group']['you_are_in']);
        $chat = $this->state('anna')['chat'];
        $this->assertSame(BotMessages::accessEnded(Membership::query()->firstOrFail()->group), end($chat)['html']);

        // 5. The second code brings her back.
        $this->act('open-link', 'anna', ['url' => DemoCodes::link(DemoCodes::RETURN)]);
        $this->act('open-link', 'anna', ['url' => $this->joinButtonUrl('anna')]);
        $this->assertTrue($this->anna()->isActive());
        $this->assertSame(GroupState::InGroup, $this->anna()->group_state);
    }

    public function test_blocking_the_bot_reaches_the_bot_and_writing_again_unblocks(): void
    {
        $this->act('message', 'maria', ['text' => '/start']);
        $this->act('block', 'maria', ['blocked' => true]);

        $maria = Member::query()->where('telegram_id', 5100000003)->sole();
        $this->assertFalse($maria->can_message);

        $this->act('message', 'maria', ['text' => '/help']);
        $this->assertTrue($maria->refresh()->can_message);
        $this->assertFalse($this->state('maria')['persona']['blocked_bot']);
    }

    public function test_leaving_the_group_keeps_access(): void
    {
        $this->act('open-link', 'anna', ['url' => DemoCodes::link(DemoCodes::JOIN)]);
        $this->act('open-link', 'anna', ['url' => $this->joinButtonUrl('anna')]);

        $this->act('leave', 'anna');

        $this->assertSame(GroupState::Left, $this->anna()->group_state);
        $this->assertTrue($this->anna()->isActive());
    }

    public function test_the_bot_cannot_remove_an_admin_in_the_simulator_either(): void
    {
        $emma = Membership::query()->whereHas('member', fn ($query) => $query->where('first_name', 'Emma'))->sole();
        $emma->update(['removal_error' => null, 'removal_retry_at' => now()->subMinute()]);

        $this->runCommand('access:process')->assertSuccessful();

        $this->assertNull($emma->refresh()->removal_retry_at);
        $this->assertSame(RemoveFromGroup::GROUP_ADMIN, $emma->removal_error);
    }

    public function test_updates_go_to_the_webhook_with_the_secret_in_telegram_format(): void
    {
        $this->act('message', 'anna', ['text' => '/status']);

        Http::assertSent(fn (Request $request) => $request->url() === 'http://app:8000/api/telegram/webhook'
            && is_int($request['update_id'])
            && $request['message']['from']['id'] === self::ANNA
            && $request['message']['chat']['type'] === 'private'
            && $request['message']['entities'][0]['type'] === 'bot_command');
    }

    public function test_joining_by_the_invite_link_is_reported_as_the_bot_api_does(): void
    {
        $this->act('open-link', 'anna', ['url' => DemoCodes::link(DemoCodes::JOIN)]);
        $link = $this->joinButtonUrl('anna');
        $this->act('open-link', 'anna', ['url' => $link]);

        // ChatJoinRequest and then ChatMemberUpdated, both with the ChatInviteLink that was used.
        Http::assertSent(fn (Request $request) => isset($request['chat_join_request'])
            && $request['chat_join_request']['user_chat_id'] === self::ANNA
            && $request['chat_join_request']['invite_link']['invite_link'] === $link
            && $request['chat_join_request']['invite_link']['creates_join_request'] === true);
        Http::assertSent(fn (Request $request) => isset($request['chat_member'])
            && $request['chat_member']['new_chat_member']['status'] === 'member'
            && $request['chat_member']['invite_link']['invite_link'] === $link
            && ! isset($request['chat_member']['via_join_request']));
    }

    public function test_mistakes_are_explained(): void
    {
        $this->postJson('/simulator/open-link', ['persona' => 'anna', 'url' => 'https://t.me/+no-such-link'])
            ->assertStatus(422)->assertJson(['message' => 'This link does not work.']);
        $this->postJson('/simulator/fast-forward', ['persona' => 'anna', 'to' => 'expired'])
            ->assertStatus(422)->assertJson(['message' => 'There is no active access to fast-forward.']);
        $this->postJson('/simulator/message', ['persona' => 'nobody', 'text' => 'hi'])->assertStatus(422);
    }

    public function test_the_page_shows_the_demo_codes(): void
    {
        $this->get('/simulator')->assertOk()->assertSee(DemoCodes::JOIN)->assertSee(DemoCodes::RETURN);
        $this->assertSame(SimulatedTelegram::GROUP_CHAT_ID, Membership::query()->firstOrFail()->group->chat_id);
    }

    public function test_annas_invite_link_is_offered_to_the_others_once_she_has_one(): void
    {
        $this->assertNull($this->state('alex')['anna_invite_link']);

        $this->act('open-link', 'anna', ['url' => DemoCodes::link(DemoCodes::JOIN)]);

        $link = $this->state('alex')['anna_invite_link'];
        $this->assertSame($this->joinButtonUrl('anna'), $link);

        // What the "Try Anna's invite link" button sends: declined for Alex.
        $this->act('open-link', 'alex', ['url' => $link]);
        $this->assertFalse($this->state('alex')['group']['you_are_in']);
    }

    public function test_reset_puts_the_personas_and_demo_codes_back_and_keeps_everything_else(): void
    {
        $before = [
            'members' => Member::query()->whereNotIn('telegram_id', [5100000001, 5100000002, 5100000003])->count(),
            'events' => EventLog::query()->count(),
            'users' => User::query()->count(),
        ];

        $this->act('open-link', 'anna', ['url' => DemoCodes::link(DemoCodes::JOIN)]);
        $this->act('open-link', 'anna', ['url' => $this->joinButtonUrl('anna')]);
        $this->act('open-link', 'alex', ['url' => $this->joinButtonUrl('anna')]);
        $this->act('block', 'maria', ['blocked' => true]);
        foreach (range(1, 5) as $i) {
            $this->act('message', 'maria', ['text' => "WRONG-CODE-{$i}"]);
        }

        $this->postJson('/simulator/reset')->assertOk();

        foreach (['anna', 'alex', 'maria'] as $persona) {
            $state = $this->state($persona);
            $this->assertSame([], $state['chat']);
            $this->assertNull($state['access']);
            $this->assertFalse($state['group']['you_are_in']);
            $this->assertFalse($state['persona']['blocked_bot']);
        }
        $this->assertNull($this->state('alex')['anna_invite_link']);
        $this->assertSame($before['members'], Member::query()->count());
        $this->assertSame($before['events'], EventLog::query()->count());
        $this->assertSame($before['users'], User::query()->count());

        // Both codes work again, and Maria is no longer locked out by her wrong guesses.
        $this->act('open-link', 'maria', ['url' => DemoCodes::link(DemoCodes::JOIN)]);
        $this->act('open-link', 'anna', ['url' => DemoCodes::link(DemoCodes::RETURN)]);
        $this->assertTrue(Membership::query()->whereHas('member', fn ($query) => $query->where('telegram_id', 5100000003))->sole()->isActive());
        $this->assertTrue($this->anna()->isActive());
    }
}
