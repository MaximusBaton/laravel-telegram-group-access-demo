<?php

namespace Tests\Feature\Telegram;

use App\Enums\UpdateStatus;
use App\Jobs\ProcessTelegramUpdate;
use App\Models\FakeBotCall;
use App\Models\TelegramUpdate;
use App\Telegram\BotMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\TelegramUpdates;
use Tests\TestCase;

class ProcessTelegramUpdateTest extends TestCase
{
    use RefreshDatabase;
    use TelegramUpdates;

    /**
     * @param  array<string, mixed>  $update
     */
    private function postUpdate(array $update): void
    {
        $this->postJson('/api/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])
            ->assertOk();
    }

    public function test_private_message_is_answered_through_the_queue(): void
    {
        // The test queue is synchronous: the update is processed and the reply sent right away.
        $this->postUpdate($this->privateMessage(1, 2001, 'hello'));

        $call = FakeBotCall::query()->sole();
        $this->assertSame('sendMessage', $call->method);
        $this->assertSame(2001, $call->params['chat_id']);
        $this->assertSame(BotMessages::notUnderstood(), $call->params['text']);
        $this->assertSame(UpdateStatus::Processed, TelegramUpdate::query()->sole()->status);
    }

    public function test_bot_does_not_answer_in_the_group(): void
    {
        $this->postUpdate($this->groupMessage(2, -1001234567890, 2001, 'hello everyone'));

        $this->assertDatabaseCount('fake_bot_calls', 0);
        $this->assertSame(UpdateStatus::Processed, TelegramUpdate::query()->sole()->status);
    }

    public function test_an_update_already_processed_is_not_handled_again(): void
    {
        $update = TelegramUpdate::query()->create([
            'update_id' => 3,
            'payload' => $this->privateMessage(3, 2001, 'hello'),
            'status' => UpdateStatus::Processed,
        ]);

        ProcessTelegramUpdate::dispatchSync($update->id);

        $this->assertDatabaseCount('fake_bot_calls', 0);
    }

    public function test_an_update_that_keeps_failing_is_marked_failed(): void
    {
        $update = TelegramUpdate::query()->create([
            'update_id' => 4,
            'payload' => $this->privateMessage(4, 2001, 'hello'),
            'status' => UpdateStatus::Pending,
        ]);

        (new ProcessTelegramUpdate($update->id))->failed(new RuntimeException('Database is down'));

        $update->refresh();
        $this->assertSame(UpdateStatus::Failed, $update->status);
        $this->assertSame('Database is down', $update->error);
    }
}
