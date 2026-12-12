<?php

namespace Tests\Feature\Api;

use App\Access\ApiGrants;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\AccessCode;
use App\Models\ApiToken;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\TelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BotTesting;
use Tests\TestCase;

class GrantApiTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const ANNA = 5100000001;

    private string $token;

    private Group $group;

    private Plan $monthly;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        [, $this->token] = ApiToken::issue('Shop');
        $this->group = Group::factory()->create();
        $this->monthly = Plan::factory()->for($this->group)->days(30)->create();
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function grant(array $body, ?string $token = null): TestResponse
    {
        return $this->postJson('/api/v1/grants', $body, ['Authorization' => 'Bearer '.($token ?? $this->token)]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function revoke(string $externalId): TestResponse
    {
        return $this->deleteJson('/api/v1/grants/'.$externalId, [], ['Authorization' => 'Bearer '.$this->token]);
    }

    private function codeFromLink(string $link): string
    {
        $this->assertMatchesRegularExpression('~^https://t\.me/demo_group_access_bot\?start=[A-Za-z0-9_-]{1,64}$~', $link);

        return substr($link, strpos($link, '=') + 1);
    }

    private function annasMembership(): ?Membership
    {
        return Membership::query()->whereHas('member', fn ($query) => $query->where('telegram_id', self::ANNA))->first();
    }

    public function test_a_grant_returns_a_personal_link_that_gives_access(): void
    {
        $response = $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->assertCreated();

        $response->assertExactJson([
            'external_id' => 'order-1001',
            'plan' => ['id' => $this->monthly->id, 'name' => '30 days'],
            'link' => $response->json('link'),
        ]);
        $this->say(self::ANNA, '/start '.$this->codeFromLink((string) $response->json('link')));

        $membership = $this->annasMembership();
        $this->assertTrue($membership?->isActive());
        $this->assertTrue($membership->ends_at?->equalTo(now()->addDays(30)));
    }

    public function test_the_same_external_id_gets_the_same_answer_and_no_second_grant(): void
    {
        $first = $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->assertCreated()->json();
        $second = $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->assertOk()->json();

        $this->assertSame($first, $second);
        $this->assertSame(1, AccessCode::query()->where('external_id', 'order-1001')->count());
    }

    public function test_the_same_external_id_with_another_plan_is_a_conflict(): void
    {
        $other = Plan::factory()->for($this->group)->days(7)->create();
        $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->assertCreated();

        $this->grant(['external_id' => 'order-1001', 'plan' => $other->id])
            ->assertStatus(409)
            ->assertJson(['message' => 'This external_id is already used for another plan.']);
        $this->assertSame($this->monthly->id, AccessCode::query()->where('external_id', 'order-1001')->sole()->plan_id);
    }

    public function test_a_link_extends_existing_access_by_the_same_rules_as_a_code(): void
    {
        $membership = Membership::factory()->for($this->monthly)->for(Member::factory()->state(['telegram_id' => self::ANNA]))
            ->endingIn('5 days')->create();
        $link = (string) $this->grant(['external_id' => 'renewal-7', 'plan' => $this->monthly->id])->json('link');

        $this->say(self::ANNA, '/start '.$this->codeFromLink($link));

        $this->assertTrue($membership->refresh()->ends_at?->equalTo(now()->addDays(35)));
    }

    public function test_delete_before_the_link_was_used_makes_it_stop_working(): void
    {
        $link = (string) $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->json('link');

        $this->revoke('order-1001')->assertOk()->assertExactJson(['external_id' => 'order-1001', 'revoked' => true]);
        $this->say(self::ANNA, '/start '.$this->codeFromLink($link));

        $this->assertNull($this->annasMembership());
        $this->assertSame('This code is not valid. Check it and try again.', $this->lastMessageTo(self::ANNA));
    }

    public function test_delete_after_the_link_was_used_revokes_the_access_and_removes_the_person(): void
    {
        $link = (string) $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->json('link');
        $this->say(self::ANNA, '/start '.$this->codeFromLink($link));
        $this->annasMembership()?->update(['group_state' => GroupState::InGroup]);

        $this->revoke('order-1001')->assertOk()->assertExactJson(['external_id' => 'order-1001', 'revoked' => true]);

        $membership = $this->annasMembership();
        $this->assertSame(MembershipStatus::Revoked, $membership?->status);
        $this->assertSame(GroupState::Left, $membership->group_state);
        $this->assertSame(['chat_id' => $this->group->chat_id, 'user_id' => self::ANNA], $this->botCalls('unbanChatMember')->sole()->params);
    }

    public function test_delete_revokes_the_whole_access_even_after_it_was_extended_with_another_code(): void
    {
        $link = (string) $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->json('link');
        $this->say(self::ANNA, '/start '.$this->codeFromLink($link));
        AccessCode::createForCode($this->monthly, 'ADMIN-GIVEN-CODE');
        $this->say(self::ANNA, 'ADMIN-GIVEN-CODE');

        $this->revoke('order-1001')->assertOk();

        $this->assertSame(MembershipStatus::Revoked, $this->annasMembership()?->status);
    }

    public function test_with_several_links_delete_ends_the_whole_access_and_an_unused_link_still_works(): void
    {
        // Two purchases, both links used: the second one extended the first.
        foreach (['order-1', 'order-2'] as $order) {
            $link = (string) $this->grant(['external_id' => $order, 'plan' => $this->monthly->id])->json('link');
            $this->say(self::ANNA, '/start '.$this->codeFromLink($link));
        }
        $unused = (string) $this->grant(['external_id' => 'order-3', 'plan' => $this->monthly->id])->json('link');
        $membership = $this->annasMembership();
        $this->assertNotNull($membership);
        $this->assertTrue($membership->ends_at?->equalTo(now()->addDays(60)));

        // Deleting one of them ends the access completely, the days of the other included.
        $this->revoke('order-1')->assertOk();
        $this->assertSame(MembershipStatus::Revoked, $membership->refresh()->status);

        // The other used link does not bring it back, and deleting it changes nothing more.
        $this->revoke('order-2')->assertOk()->assertExactJson(['external_id' => 'order-2', 'revoked' => true]);
        $this->assertSame(MembershipStatus::Revoked, $membership->refresh()->status);

        // A link not used yet still works and gives new access from today.
        $this->say(self::ANNA, '/start '.$this->codeFromLink($unused));
        $membership->refresh();
        $this->assertTrue($membership->isActive());
        $this->assertTrue($membership->ends_at?->equalTo(now()->addDays(30)));
    }

    public function test_repeating_delete_answers_the_same_and_changes_nothing(): void
    {
        $link = (string) $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->json('link');
        $this->say(self::ANNA, '/start '.$this->codeFromLink($link));
        $this->annasMembership()?->update(['group_state' => GroupState::InGroup]);

        $first = $this->revoke('order-1001')->assertOk()->json();
        $events = EventLog::query()->count();
        $second = $this->revoke('order-1001')->assertOk()->json();

        $this->assertSame($first, $second);
        $this->assertSame($events, EventLog::query()->count());
        $this->assertCount(1, $this->botCalls('unbanChatMember'));
    }

    public function test_a_revoked_external_id_cannot_be_granted_again(): void
    {
        $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->assertCreated();
        $this->revoke('order-1001')->assertOk();

        $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->assertStatus(409);
    }

    public function test_unknown_external_id_on_delete(): void
    {
        $this->revoke('no-such-order')->assertNotFound();
    }

    public function test_invalid_input(): void
    {
        $disabled = Plan::factory()->for($this->group)->create(['is_active' => false]);

        $this->grant(['plan' => $this->monthly->id])->assertUnprocessable()->assertJsonValidationErrors('external_id');
        $this->grant(['external_id' => 'has spaces', 'plan' => $this->monthly->id])->assertUnprocessable();
        $this->grant(['external_id' => 'order-1', 'plan' => 999999])->assertUnprocessable()->assertJsonValidationErrors('plan');
        $this->grant(['external_id' => 'order-1', 'plan' => $disabled->id])->assertUnprocessable()->assertJsonValidationErrors('plan');
        $this->assertDatabaseCount('access_codes', 0);
    }

    public function test_requests_without_a_valid_token_are_refused(): void
    {
        $this->postJson('/api/v1/grants', ['external_id' => 'x', 'plan' => $this->monthly->id])->assertUnauthorized();
        $this->grant(['external_id' => 'x', 'plan' => $this->monthly->id], 'gat_wrong')->assertUnauthorized();
        $this->deleteJson('/api/v1/grants/x')->assertUnauthorized();
        $this->assertDatabaseCount('access_codes', 0);
    }

    public function test_guessing_tokens_is_limited(): void
    {
        for ($i = 0; $i < AuthenticateApiToken::MAX_FAILURES_PER_MINUTE; $i++) {
            $this->grant(['external_id' => 'x', 'plan' => 1], 'gat_guess_'.$i)->assertUnauthorized();
        }

        // Even the right token waits now, from this address.
        $this->grant(['external_id' => 'x', 'plan' => $this->monthly->id])->assertStatus(429);
    }

    public function test_requests_are_limited_per_token(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->revoke('unknown-'.$i)->assertNotFound();
        }

        $this->revoke('unknown-60')->assertStatus(429);

        // Another token has its own limit.
        [, $other] = ApiToken::issue('CRM');
        $this->deleteJson('/api/v1/grants/unknown', [], ['Authorization' => 'Bearer '.$other])->assertNotFound();
    }

    public function test_tokens_are_stored_only_as_hashes_and_shown_once_by_the_command(): void
    {
        $this->assertDatabaseMissing('api_tokens', ['token_hash' => $this->token]);

        $this->runCommand('api:token', ['name' => 'Website'])
            ->expectsOutputToContain('Copy it now')
            ->assertSuccessful();
        $this->assertDatabaseHas('api_tokens', ['name' => 'Website']);
    }

    public function test_the_full_link_code_is_not_kept_in_the_event_log_or_the_stored_update(): void
    {
        $link = (string) $this->grant(['external_id' => 'order-1001', 'plan' => $this->monthly->id])->json('link');
        $code = $this->codeFromLink($link);
        $this->say(self::ANNA, '/start '.$code);

        $this->assertSame($code, app(ApiGrants::class)->codeFor('order-1001'));
        $this->assertStringNotContainsString($code, (string) json_encode(EventLog::query()->get()->toArray()));
        $this->assertStringNotContainsString($code, (string) json_encode(TelegramUpdate::query()->get()->toArray()));
    }
}
