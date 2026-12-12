<?php

namespace Tests\Feature\Admin;

use App\Access\Delivery;
use App\Access\MemberMessenger;
use App\Enums\EventType;
use App\Enums\MembershipStatus;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Jobs\SendTelegramMessage;
use App\Models\EventLog;
use App\Models\Member;
use App\Models\Membership;
use App\Models\SimulatedUser;
use App\Models\User;
use App\Telegram\BotApi;
use App\Telegram\BotMessages;
use App\Telegram\Exceptions\TelegramUnavailableException;
use App\Telegram\UpdateInbox;
use Database\Seeders\DemoSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Support\BotTesting;
use Tests\TestCase;

/**
 * The bot tells a person when an admin gives, extends or revokes their access.
 * The access changes whether or not the message arrives; the admin sees which it was.
 */
class AdminMessagesTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->seed(DemoSeeder::class);
        $this->actingAs(User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->sole());

        Http::fake(['app:8000/api/telegram/webhook' => function (Request $request) {
            app(UpdateInbox::class)->receive($request->data());

            return Http::response(['ok' => true]);
        }]);
    }

    private function person(string $firstName): Member
    {
        return Member::query()->where('first_name', $firstName)->sole();
    }

    private function membershipOf(Member $member): Membership
    {
        return Membership::query()->where('member_id', $member->id)->sole();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extend(Member $member, array $data): void
    {
        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($member), $data + ['group_id' => $this->membershipOf($member)->group_id ?? 1, 'lifetime' => false])
            ->assertHasNoActionErrors();
    }

    public function test_a_person_outside_the_group_gets_the_end_date_and_the_join_button(): void
    {
        $isabella = $this->person('Isabella');
        $endsAt = $this->membershipOf($isabella)->ends_at?->copy()->addDays(10);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($isabella), ['group_id' => $this->membershipOf($isabella)->group_id, 'lifetime' => false, 'days' => 10])
            ->assertNotified('Access extended');

        $this->assertNotNull($endsAt);
        $text = $this->lastMessageTo((int) $isabella->telegram_id);
        $this->assertStringContainsString('is extended until '.BotMessages::date($endsAt), $text);
        $this->assertStringContainsString('Tap the button to ask to join', $text);
        $this->assertSame('Join the group', $this->lastMarkupTo((int) $isabella->telegram_id)['inline_keyboard'][0][0]['text'] ?? null);
    }

    public function test_a_person_in_the_group_gets_the_new_date_without_a_button(): void
    {
        $sofia = $this->person('Sofia');

        $this->extend($sofia, ['lifetime' => true]);

        $this->assertStringContainsString('is now lifetime', $this->lastMessageTo((int) $sofia->telegram_id));
        $this->assertStringContainsString('You are already in the group.', $this->lastMessageTo((int) $sofia->telegram_id));
        $this->assertNull($this->lastMarkupTo((int) $sofia->telegram_id));
    }

    public function test_someone_without_access_before_is_told_too(): void
    {
        $jonas = $this->person('Jonas');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($jonas), ['group_id' => $this->membershipOf($this->person('Sofia'))->group_id, 'lifetime' => false, 'days' => 30])
            ->assertNotified('Access given');

        $this->assertStringContainsString('is active until '.BotMessages::date(now()->addDays(30)), $this->lastMessageTo((int) $jonas->telegram_id));
    }

    public function test_revoked_access_is_explained_to_the_person(): void
    {
        $sofia = $this->person('Sofia');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('revoke')->table($sofia))
            ->assertNotified('Access revoked');

        $this->assertSame(BotMessages::accessRevoked($this->membershipOf($sofia)->group), $this->lastMessageTo((int) $sofia->telegram_id));
        $this->assertCount(1, $this->messagesTo((int) $sofia->telegram_id));
    }

    public function test_a_person_who_blocked_the_bot_still_loses_access_and_the_admin_is_told(): void
    {
        $sofia = $this->person('Sofia');
        // Blocked in Telegram; the bot has not noticed yet.
        SimulatedUser::query()->whereKey($sofia->telegram_id)->update(['has_blocked_bot' => true]);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('revoke')->table($sofia))
            ->assertNotified('Access revoked');

        $this->assertSame(MembershipStatus::Revoked, $this->membershipOf($sofia)->status);
        $this->assertSame([], $this->messagesTo((int) $sofia->telegram_id));
        $this->assertFalse($sofia->refresh()->can_message);
        $this->assertSame(['reason' => 'The person blocked the bot.'], EventLog::query()->where('type', EventType::MessageUndeliverable)->where('member_id', $sofia->id)->sole()->data);
    }

    public function test_a_known_block_does_not_stop_an_extension(): void
    {
        $ethan = $this->person('Ethan');
        $endsAt = $this->membershipOf($ethan)->ends_at;

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($ethan), ['group_id' => $this->membershipOf($ethan)->group_id, 'lifetime' => false, 'days' => 30]);

        $this->assertTrue($this->membershipOf($ethan)->ends_at?->equalTo($endsAt?->copy()->addDays(30)));
        $this->assertSame([], $this->messagesTo((int) $ethan->telegram_id));
        $this->assertTrue(EventLog::query()->where('type', EventType::MessageUndeliverable)->where('member_id', $ethan->id)->exists());
    }

    public function test_the_admin_sees_whether_the_message_arrived(): void
    {
        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('revoke')->table($this->person('Ethan')))
            ->assertNotified(Notification::make()->warning()->title('Access revoked')
                ->body("The bot's message did not reach this person: they blocked the bot or never started it. The details are in the event log.")->persistent());

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('revoke')->table($this->person('Sofia')))
            ->assertNotified(Notification::make()->success()->title('Access revoked')->body('The bot told them.'));
    }

    public function test_when_telegram_does_not_respond_the_message_is_sent_later(): void
    {
        Queue::fake();
        $sofia = $this->person('Sofia');
        $this->mock(BotApi::class, fn (MockInterface $mock) => $mock->shouldReceive('sendMessage')
            ->andThrow(new TelegramUnavailableException('sendMessage', 502, 'Bad Gateway')));

        $delivery = app(MemberMessenger::class)->sendNow($sofia, 'Hello');

        $this->assertSame(Delivery::Later, $delivery);
        Queue::assertPushed(SendTelegramMessage::class, fn (SendTelegramMessage $job) => $job->chatId === $sofia->telegram_id && $job->html === 'Hello');
    }

    public function test_a_message_from_the_queue_that_meets_a_block_is_in_the_event_log(): void
    {
        $sofia = $this->person('Sofia');
        SimulatedUser::query()->whereKey($sofia->telegram_id)->update(['has_blocked_bot' => true]);

        SendTelegramMessage::dispatchSync((int) $sofia->telegram_id, 'Hello');

        $this->assertFalse($sofia->refresh()->can_message);
        $this->assertTrue(EventLog::query()->where('type', EventType::MessageUndeliverable)->where('member_id', $sofia->id)->exists());
    }
}
