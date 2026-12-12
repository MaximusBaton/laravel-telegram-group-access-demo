<?php

namespace Tests\Feature\Admin;

use App\Access\AccessCodeGenerator;
use App\Enums\EventType;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Plan;
use App\Models\TelegramUpdate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\BotTesting;
use Tests\TestCase;

class AccessCodeGeneratorTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private User $admin;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->plan = Plan::factory()->for(Group::factory())->days(30)->create();
    }

    public function test_codes_are_stored_only_as_a_hash_and_the_last_four_characters(): void
    {
        $codes = app(AccessCodeGenerator::class)->create($this->plan, 3, 2, now()->addMonth(), $this->admin);

        $this->assertCount(3, $codes);
        $this->assertCount(3, array_unique($codes));

        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[A-HJ-NP-Za-km-z2-9]{16}$/', $code);
            $stored = AccessCode::query()->where('code_hash', AccessCode::hash($code))->sole();
            $this->assertSame(substr($code, -4), $stored->last_four);
            $this->assertSame(2, $stored->max_uses);
            $this->assertStringNotContainsString($code, (string) json_encode($stored->getAttributes()));
        }

        $event = EventLog::query()->where('type', EventType::CodesCreated)->sole();
        $this->assertEquals(['plan' => '30 days', 'count' => 3, 'max_uses' => 2], $event->data);
    }

    public function test_a_full_code_is_never_written_to_the_event_log_or_the_application_log(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        Log::info('The listener works.');

        [$used, $wrongLater, $revoked] = app(AccessCodeGenerator::class)->create($this->plan, 3, 1, null, $this->admin);
        $this->say(5200000001, '/start '.$used);
        $this->say(5200000002, $used);
        app(AccessCodeGenerator::class)->revoke(AccessCode::query()->where('code_hash', AccessCode::hash($revoked))->sole(), $this->admin);
        $this->say(5200000003, $revoked);

        $everything = json_encode(EventLog::query()->get()->toArray()).json_encode($logged)
            .json_encode(TelegramUpdate::query()->get()->toArray());

        $this->assertNotEmpty($logged);
        foreach ([$used, $wrongLater, $revoked] as $code) {
            $this->assertStringNotContainsString($code, $everything);
        }
        $this->assertStringContainsString(substr($revoked, -4), $everything);
    }

    public function test_revoking_a_code_twice_changes_nothing(): void
    {
        [$code] = app(AccessCodeGenerator::class)->create($this->plan, 1, 1, null, $this->admin);
        $accessCode = AccessCode::query()->where('code_hash', AccessCode::hash($code))->sole();

        app(AccessCodeGenerator::class)->revoke($accessCode, $this->admin);
        app(AccessCodeGenerator::class)->revoke($accessCode->refresh(), $this->admin);

        $this->assertNotNull($accessCode->revoked_at);
        $this->assertFalse($accessCode->isUsable());
        $this->assertSame(1, EventLog::query()->where('type', EventType::CodeRevoked)->count());
    }
}
