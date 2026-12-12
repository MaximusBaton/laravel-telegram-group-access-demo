<?php

namespace Tests\Feature\Telegram;

use App\Jobs\SendTelegramMessage;
use App\Models\Member;
use App\Telegram\BotApi;
use App\Telegram\HttpBotApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SendTelegramMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(BotApi::class, new HttpBotApi('123456:TEST-TOKEN'));
        config(['queue.default' => 'database']);
    }

    private function runQueuedJobOnce(): void
    {
        $this->runCommand('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();
    }

    public function test_r08_on_429_the_job_is_retried_after_retry_after_seconds(): void
    {
        $this->freezeTime();
        Http::fake([
            '*/sendMessage' => Http::response([
                'ok' => false,
                'error_code' => 429,
                'description' => 'Too Many Requests: retry after 7',
                'parameters' => ['retry_after' => 7],
            ], 429),
        ]);

        SendTelegramMessage::dispatch(2001, 'Your access ends in 3 days.');
        $this->runQueuedJobOnce();

        $job = DB::table('jobs')->sole();
        $this->assertSame(now()->addSeconds(7)->timestamp, (int) $job->available_at);
        $this->assertSame(1, (int) $job->attempts);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_403_marks_the_member_unreachable_without_retrying(): void
    {
        $member = Member::query()->create(['telegram_id' => 2001, 'first_name' => 'Anna', 'can_message' => true]);
        Http::fake([
            '*/sendMessage' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403),
        ]);

        SendTelegramMessage::dispatch(2001, 'Your access ends in 3 days.');
        $this->runQueuedJobOnce();

        $this->assertFalse($member->refresh()->can_message);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_5xx_is_retried_with_a_pause(): void
    {
        $this->freezeTime();
        Http::fake(['*/sendMessage' => Http::response('Bad Gateway', 502)]);

        SendTelegramMessage::dispatch(2001, 'Hi');
        $this->runQueuedJobOnce();

        $job = DB::table('jobs')->sole();
        $this->assertSame(now()->addSeconds(5)->timestamp, (int) $job->available_at);
    }

    public function test_400_fails_at_once(): void
    {
        Http::fake([
            '*/sendMessage' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400),
        ]);

        SendTelegramMessage::dispatch(2001, 'Hi');
        $this->runQueuedJobOnce();

        $this->assertDatabaseCount('jobs', 0);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('chat not found', (string) $failed->exception);
        $this->assertStringNotContainsString('TEST-TOKEN', (string) $failed->exception);
    }
}
