<?php

namespace Tests\Feature\Bot;

use App\Enums\EventType;
use App\Enums\GroupState;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use App\Telegram\BotMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BotTesting;
use Tests\TestCase;

class CommandsTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const ANNA = 5100000001;

    public function test_start_without_a_code_greets_and_explains(): void
    {
        $this->say(self::ANNA, '/start');

        $this->assertSame(BotMessages::welcome('Anna'), $this->lastMessageTo(self::ANNA));
    }

    public function test_help_and_unknown_commands(): void
    {
        $this->say(self::ANNA, '/help');
        $this->assertSame(BotMessages::help(), $this->lastMessageTo(self::ANNA));

        $this->say(self::ANNA, '/pay');
        $this->assertSame(BotMessages::notUnderstood(), $this->lastMessageTo(self::ANNA));

        $this->say(self::ANNA, 'How do I get in?');
        $this->assertSame(BotMessages::notUnderstood(), $this->lastMessageTo(self::ANNA));
    }

    public function test_status_shows_the_end_date_and_the_link_when_not_in_the_group(): void
    {
        $this->freezeSecond();
        $group = Group::factory()->create(['invite_link' => 'https://t.me/+club']);
        Membership::factory()->for(Plan::factory()->for($group))->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->endingIn('12 days')->inGroupState(GroupState::NotJoined)->create();

        $this->say(self::ANNA, '/status');

        $this->assertSame(
            "<b>Sample Members Club</b>\nActive until ".now()->addDays(12)->format('j M Y, H:i')." UTC\nYou are not in the group yet.",
            $this->lastMessageTo(self::ANNA),
        );
        $this->assertSame('https://t.me/+club', data_get($this->lastMarkupTo(self::ANNA), 'inline_keyboard.0.0.url'));
    }

    public function test_status_without_access(): void
    {
        $this->say(self::ANNA, '/status');

        $this->assertSame(BotMessages::noAccess(), $this->lastMessageTo(self::ANNA));
    }

    public function test_the_bot_does_not_answer_in_the_group(): void
    {
        $this->sendUpdate($this->groupMessage(50, -1001000000001, self::ANNA, '/status'));

        $this->assertDatabaseCount('fake_bot_calls', 0);
    }

    public function test_writing_to_the_bot_again_after_blocking_it_clears_the_unreachable_mark(): void
    {
        $member = Member::factory()->create(['telegram_id' => self::ANNA, 'can_message' => false]);

        $this->say(self::ANNA, '/status');

        $this->assertTrue($member->refresh()->can_message);
        $this->assertNotEmpty($this->messagesTo(self::ANNA));
    }

    public function test_blocking_and_unblocking_the_bot_is_tracked(): void
    {
        $member = Member::factory()->create(['telegram_id' => self::ANNA, 'can_message' => true]);
        $change = fn (string $old, string $new) => [
            'update_id' => random_int(1000, 999999),
            'my_chat_member' => [
                'chat' => ['id' => self::ANNA, 'type' => 'private', 'first_name' => 'Anna'],
                'from' => $this->user(self::ANNA),
                'date' => 1765540800,
                'old_chat_member' => ['user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Bot'], 'status' => $old],
                'new_chat_member' => ['user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'Bot'], 'status' => $new],
            ],
        ];

        $this->sendUpdate($change('member', 'kicked'));
        $this->assertFalse($member->refresh()->can_message);
        $this->assertDatabaseHas('event_logs', ['type' => EventType::BotBlocked->value, 'member_id' => $member->id]);

        $this->sendUpdate($change('kicked', 'member'));
        $this->assertTrue($member->refresh()->can_message);
    }

    public function test_r15_names_with_html_are_escaped_in_bot_messages(): void
    {
        $this->sendUpdate($this->privateMessage(60, self::ANNA, '/start', '<b>Anna</b> & <a href="https://evil.example">co</a>'));

        $this->assertStringStartsWith(
            'Hi, &lt;b&gt;Anna&lt;/b&gt; &amp; &lt;a href=&quot;https://evil.example&quot;&gt;co&lt;/a&gt;!',
            $this->lastMessageTo(self::ANNA),
        );
    }

    public function test_r15_group_titles_are_escaped_in_bot_messages(): void
    {
        $group = Group::factory()->create(['title' => 'Club <i>VIP</i> & friends']);

        $this->assertSame(
            "I can't let you into <b>Club &lt;i&gt;VIP&lt;/i&gt; &amp; friends</b>: you don't have active access. If you have an access code, send it to me.",
            BotMessages::joinDeclined($group),
        );
    }
}
