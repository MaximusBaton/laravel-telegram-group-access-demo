<?php

namespace Tests\Feature\Admin;

use App\Access\GroupConnector;
use App\Access\MembershipQueries;
use App\Enums\Actor;
use App\Enums\EventType;
use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Filament\Resources\AccessCodes\Pages\CreateAccessCodes;
use App\Filament\Resources\AccessCodes\Pages\ListAccessCodes;
use App\Filament\Resources\EventLogs\Pages\ListEventLogs;
use App\Filament\Resources\Groups\Pages\ListGroups;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Widgets\AccessStats;
use App\Filament\Widgets\GroupsMissingRights;
use App\Filament\Widgets\MembershipsNeedingAttention;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Telegram\BotApi;
use App\Telegram\BotMessages;
use App\Telegram\UpdateInbox;
use Database\Seeders\DemoSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Support\BotTesting;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use BotTesting;
    use RefreshDatabase;

    private const PAGES = ['/admin', '/admin/members', '/admin/access-codes', '/admin/access-codes/create', '/admin/plans', '/admin/groups', '/admin/event-logs'];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->seed(DemoSeeder::class);
        $this->admin = User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->sole();

        // Seeded people live in the simulator: removing one sends a "left" update to the webhook.
        Http::fake(['app:8000/api/telegram/webhook' => function (Request $request) {
            app(UpdateInbox::class)->receive($request->data());

            return Http::response(['ok' => true]);
        }]);
    }

    private function person(string $firstName): Member
    {
        return Member::query()->where('first_name', $firstName)->sole();
    }

    private function membershipOf(string $firstName): Membership
    {
        return Membership::query()->where('member_id', $this->person($firstName)->id)->sole();
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        foreach (self::PAGES as $page) {
            $this->get($page)->assertRedirect('/admin/login');
        }
    }

    public function test_users_not_marked_as_admins_are_refused(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        foreach (self::PAGES as $page) {
            $this->get($page)->assertForbidden();
        }
    }

    public function test_admins_open_every_page(): void
    {
        $this->actingAs($this->admin);

        foreach ([...self::PAGES, '/admin/plans/'.Plan::query()->value('id').'/edit'] as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_r15_names_from_telegram_are_shown_as_text(): void
    {
        $member = Member::factory()->create(['first_name' => '<script>alert(1)</script>', 'username' => '<b>bold</b>']);
        Membership::factory()->for($member)->for(Plan::query()->firstOrFail())->create(['status' => MembershipStatus::None]);
        EventLog::record(EventType::UnlistedMemberJoined, Actor::Bot, member: $member);
        $this->actingAs($this->admin);

        foreach (['/admin/members', '/admin/event-logs'] as $page) {
            $this->get($page)
                ->assertOk()
                ->assertDontSee('<script>alert(1)</script>', false)
                ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        }

        // Dashboard widgets load after the page, by themselves.
        Livewire::test(MembershipsNeedingAttention::class)
            ->assertDontSeeHtml('<script>alert(1)</script>')
            ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;');
    }

    public function test_the_dashboard_counts_only_real_access(): void
    {
        $memberships = Membership::query()->orderBy('id')->get();
        $active = $memberships->filter(fn (Membership $m) => $m->isActive());
        $this->actingAs($this->admin);

        // Status "none" (Daniel, in the group around the bot) is not access.
        $this->assertFalse($active->contains(fn (Membership $m) => $m->status === MembershipStatus::None));
        $this->assertSame($active->values()->modelKeys(), MembershipQueries::active(Membership::query())->orderBy('id')->pluck('id')->all());
        $this->assertSame(
            $memberships->filter(fn (Membership $m) => $m->group_state === GroupState::RemovalFailed || $m->isNotOnTheList())->values()->modelKeys(),
            MembershipQueries::needsAttention(Membership::query())->orderBy('id')->pluck('id')->all(),
        );

        $expiring = $active->filter(fn (Membership $m) => $m->ends_at !== null && $m->ends_at->lte(now()->addDays(7)));
        $html = Livewire::test(AccessStats::class)->html();
        preg_match_all('~fi-wi-stats-overview-stat-value">\s*(\d+)\s*<~', $html, $values);

        // Daniel (not on the list), Emma and Ava (removal failed); the group's rights are fine.
        $this->assertSame([(string) $active->count(), (string) $expiring->count(), '3'], $values[1]);

        Livewire::test(MembershipsNeedingAttention::class)
            ->assertCanSeeTableRecords([$this->membershipOf('Emma'), $this->membershipOf('Ava'), $this->membershipOf('Daniel')])
            ->assertCanNotSeeTableRecords([$this->membershipOf('Sofia'), $this->membershipOf('Chloe')])
            ->assertActionHidden(TestAction::make('remove')->table($this->membershipOf('Emma')))
            ->assertSee('Take away their admin rights in Telegram');
    }

    public function test_members_are_found_by_name_username_and_telegram_id(): void
    {
        $this->actingAs($this->admin);
        $sofia = $this->person('Sofia');

        Livewire::test(ListMembers::class)
            ->searchTable('sofia')
            ->assertCanSeeTableRecords([$sofia])
            ->assertCanNotSeeTableRecords([$this->person('Noah')])
            ->searchTable((string) $sofia->telegram_id)
            ->assertCanSeeTableRecords([$sofia])
            ->assertCountTableRecords(1);
    }

    public function test_only_people_in_the_group_without_access_are_marked_not_on_the_list(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListMembers::class)
            ->filterTable('attention')
            ->assertCanSeeTableRecords([$this->person('Daniel'), $this->person('Emma'), $this->person('Ava')])
            ->assertCanNotSeeTableRecords([$this->person('Sofia'), $this->person('Mia'), $this->person('Jonas')])
            ->assertTableColumnStateSet('attention', 'Not on the list', $this->person('Daniel'))
            ->assertTableColumnStateSet('attention', 'Removal failed', $this->person('Emma'))
            ->assertTableColumnStateNotSet('attention', 'Not on the list', $this->person('Emma'));
    }

    public function test_an_admin_extends_access_by_the_same_rules_as_a_code(): void
    {
        $this->actingAs($this->admin);
        $sofia = $this->membershipOf('Sofia');
        $endsAt = $sofia->ends_at;

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($sofia->member), ['group_id' => $sofia->group_id, 'lifetime' => false, 'days' => 10])
            ->assertHasNoActionErrors()
            ->assertNotified('Access extended');

        $this->assertTrue($sofia->refresh()->ends_at?->equalTo($endsAt?->copy()->addDays(10)));
        $this->assertSame($this->admin->id, EventLog::query()->where('type', EventType::AccessExtended)->latest('id')->value('user_id'));
    }

    public function test_an_admin_cannot_shorten_lifetime_access(): void
    {
        $this->actingAs($this->admin);
        $noah = $this->membershipOf('Noah');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($noah->member), ['group_id' => $noah->group_id, 'lifetime' => false, 'days' => 10])
            ->assertNotified('This person already has lifetime access');

        $this->assertNull($noah->refresh()->ends_at);
    }

    public function test_an_admin_gives_access_to_someone_who_had_none(): void
    {
        $this->actingAs($this->admin);
        $jonas = $this->person('Jonas');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($jonas), ['group_id' => Group::query()->value('id'), 'lifetime' => true])
            ->assertNotified('Access given');

        $membership = $this->membershipOf('Jonas');
        $this->assertTrue($membership->isActive());
        $this->assertNull($membership->ends_at);
        $this->assertSame(GroupState::NotJoined, $membership->group_state);
    }

    public function test_revoking_access_removes_the_person_from_the_group(): void
    {
        $this->actingAs($this->admin);
        $sofia = $this->membershipOf('Sofia');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('revoke')->table($sofia->member))
            ->assertNotified('Access revoked');

        $sofia->refresh();
        $this->assertSame(MembershipStatus::Revoked, $sofia->status);
        $this->assertSame(GroupState::Left, $sofia->group_state);
        $this->assertSame((int) $sofia->member->telegram_id, $this->botCalls('unbanChatMember')->sole()->params['user_id']);
    }

    public function test_people_not_on_the_list_are_removed_and_failed_removals_retried(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListMembers::class)
            ->assertActionHidden(TestAction::make('removeFromGroup')->table($this->person('Sofia')))
            ->assertActionHidden(TestAction::make('removeFromGroup')->table($this->person('Emma')))
            ->assertActionHasLabel(TestAction::make('removeFromGroup')->table($this->person('Ava')), 'Retry removal')
            ->callAction(TestAction::make('removeFromGroup')->table($this->person('Daniel')))
            ->callAction(TestAction::make('removeFromGroup')->table($this->person('Ava')));

        $this->assertSame(GroupState::Left, $this->membershipOf('Daniel')->group_state);
        $ava = $this->membershipOf('Ava');
        $this->assertSame(GroupState::Left, $ava->group_state);
        $this->assertNull($ava->removal_retry_at);
    }

    public function test_erasing_personal_data_from_the_panel(): void
    {
        $this->actingAs($this->admin);
        $sofia = $this->person('Sofia');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('erase')->table($sofia))
            ->assertNotified('Personal data erased');

        $this->assertNull($sofia->refresh()->telegram_id);
        $this->assertSame(MembershipStatus::Revoked, Membership::query()->where('member_id', $sofia->id)->sole()->status);
    }

    public function test_erasing_a_group_admin_is_refused_with_a_reason(): void
    {
        $this->actingAs($this->admin);
        $emma = $this->person('Emma');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('erase')->table($emma))
            ->assertNotified('Nothing was erased');

        $this->assertSame('Emma', $emma->refresh()->first_name);
    }

    public function test_new_codes_are_shown_once_and_kept_nowhere(): void
    {
        $this->actingAs($this->admin);
        $plan = Plan::query()->where('name', '30 days')->sole();
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        $eventsBefore = EventLog::query()->max('id');

        $page = Livewire::test(CreateAccessCodes::class)
            ->fillForm(['plan_id' => $plan->id, 'count' => 3, 'max_uses' => 1, 'expires_at' => null])
            ->call('generate')
            ->assertHasNoFormErrors();

        $codes = $page->get('codes');
        $this->assertCount(3, $codes);
        foreach ($codes as $code) {
            $page->assertSee($code);
            $this->assertTrue(AccessCode::query()->where('code_hash', AccessCode::hash($code))->exists());
        }

        $page->call('downloadCsv')->assertFileDownloaded('access-codes.csv');

        // Nothing outside the page has the codes.
        $kept = json_encode(session()->all()).json_encode($logged)
            .json_encode(EventLog::query()->where('id', '>', $eventsBefore)->get()->toArray())
            .json_encode(AccessCode::query()->get()->toArray())
            .json_encode(TelegramUpdate::query()->get()->toArray());
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $kept);
        }

        // Hidden on request, and a fresh page does not have them.
        $page->call('forget')->assertDontSee($codes[0]);
        Livewire::test(CreateAccessCodes::class)->assertDontSee($codes[0])->assertSet('codes', []);
    }

    public function test_the_csv_has_codes_and_links(): void
    {
        $this->actingAs($this->admin);
        $plan = Plan::query()->where('name', '30 days')->sole();

        $page = Livewire::test(CreateAccessCodes::class)
            ->fillForm(['plan_id' => $plan->id, 'count' => 2, 'max_uses' => 5])
            ->call('generate');
        [$first, $second] = $page->get('codes');

        $page->call('downloadCsv')->assertFileDownloaded('access-codes.csv',
            "code,link\n{$first},https://t.me/demo_group_access_bot?start={$first}\n{$second},https://t.me/demo_group_access_bot?start={$second}\n");
    }

    public function test_codes_need_an_active_plan_and_sane_numbers(): void
    {
        $this->actingAs($this->admin);
        $disabled = Plan::query()->firstOrFail();
        $disabled->update(['is_active' => false]);
        $codesBefore = AccessCode::query()->count();

        Livewire::test(CreateAccessCodes::class)
            ->fillForm(['plan_id' => $disabled->id, 'count' => 0, 'max_uses' => 1, 'expires_at' => now()->subDay()->format('Y-m-d H:i:s')])
            ->call('generate')
            ->assertHasFormErrors(['plan_id', 'count', 'expires_at'])
            ->assertSet('codes', []);

        $this->assertSame($codesBefore, AccessCode::query()->count());
    }

    public function test_a_code_is_revoked_after_confirmation(): void
    {
        $this->actingAs($this->admin);
        $code = AccessCode::query()->whereNull('revoked_at')->whereNull('external_id')->firstOrFail();

        Livewire::test(ListAccessCodes::class)
            ->assertTableColumnStateSet('last_four', $code->last_four, $code)
            ->callAction(TestAction::make('revoke')->table($code));

        $this->assertNotNull($code->refresh()->revoked_at);
        $this->assertTrue(EventLog::query()->where('type', EventType::CodeRevoked)->exists());
    }

    public function test_plans_are_created_edited_and_disabled_but_not_deleted(): void
    {
        $this->actingAs($this->admin);
        $group = Group::query()->firstOrFail();

        Livewire::test(ListPlans::class)
            ->callAction('create', ['group_id' => $group->id, 'name' => 'Founders', 'duration_days' => null, 'is_active' => true])
            ->assertHasNoActionErrors();
        $plan = Plan::query()->where('name', 'Founders')->sole();
        $this->assertTrue($plan->isLifetime());

        Livewire::test(ListPlans::class)
            ->callAction(TestAction::make('disable')->table($plan))
            ->assertActionHidden(TestAction::make('disable')->table($plan))
            ->assertActionVisible(TestAction::make('enable')->table($plan));
        $this->assertFalse($plan->refresh()->is_active);

        Livewire::test(EditPlan::class, ['record' => $plan->id])
            ->assertActionDoesNotExist('delete')
            ->fillForm(['name' => 'Founders club', 'duration_days' => 90])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(90, $plan->refresh()->duration_days);
    }

    public function test_a_group_is_connected_and_its_rights_checked(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListGroups::class)
            ->callAction('connect', ['chat_id' => -1001000000555])
            ->assertNotified('Connected: Simulated group');

        $group = Group::query()->where('chat_id', -1001000000555)->sole();
        $this->assertSame([], $group->missingRights());

        Livewire::test(ListGroups::class)
            ->callAction('connect', ['chat_id' => 12345])
            ->assertHasActionErrors(['chat_id']);
    }

    public function test_a_basic_group_is_refused_with_the_reason(): void
    {
        $this->actingAs($this->admin);
        $this->mock(BotApi::class, fn (MockInterface $mock) => $mock->shouldReceive('getChat')
            ->andReturn(['id' => -4123456789, 'type' => 'group', 'title' => 'Book Club']));

        Livewire::test(ListGroups::class)
            ->assertActionExists('connect')
            ->callAction('connect', ['chat_id' => -4123456789])
            ->assertNotified(Notification::make()->danger()->title('This chat cannot be connected')->body(GroupConnector::BASIC_GROUP)->persistent());

        $this->assertFalse(Group::query()->where('chat_id', -4123456789)->exists());
    }

    public function test_the_event_log_is_filtered_by_member_type_and_date(): void
    {
        $this->actingAs($this->admin);
        $mia = $this->person('Mia');
        $miasEvents = EventLog::query()->where('member_id', $mia->id)->get();
        $others = EventLog::query()->where('member_id', '!=', $mia->id)->limit(5)->get();

        Livewire::test(ListEventLogs::class)
            ->filterTable('member', $mia->id)
            ->assertCanSeeTableRecords($miasEvents)
            ->assertCanNotSeeTableRecords($others);

        $expired = EventLog::query()->where('type', EventType::AccessExpired)->get();
        Livewire::test(ListEventLogs::class)
            ->filterTable('type', [EventType::AccessExpired->value])
            ->assertCanSeeTableRecords($expired)
            ->assertCountTableRecords($expired->count());

        $today = EventLog::query()->where('created_at', '>=', now()->startOfDay())->get();
        Livewire::test(ListEventLogs::class)
            ->filterTable('date', ['from' => now()->toDateString(), 'until' => now()->toDateString()])
            ->assertCountTableRecords($today->count());
    }

    public function test_the_member_page_links_to_their_events(): void
    {
        $this->actingAs($this->admin);
        $mia = $this->person('Mia');

        $this->get('/admin/event-logs?filters[member][value]='.$mia->id)->assertOk();
        Livewire::withQueryParams(['filters' => ['member' => ['value' => $mia->id]]])
            ->test(ListEventLogs::class)
            ->assertCountTableRecords(EventLog::query()->where('member_id', $mia->id)->count());
    }

    public function test_the_dashboard_explains_problems_in_plain_words(): void
    {
        $this->actingAs($this->admin);
        $ava = $this->membershipOf('Ava');

        Livewire::test(MembershipsNeedingAttention::class)
            ->assertSee("This person is a group admin, so the bot can't remove them. Take away their admin rights in Telegram first.")
            ->assertSee('Telegram did not respond. The bot tries again at '.$ava->removal_retry_at?->format('H:i').' UTC.')
            ->assertSee('In the group without valid access.')
            ->assertDontSee('unbanChatMember')
            ->assertDontSee('502')
            ->assertDontSee('Bad Request');
    }

    public function test_every_time_in_the_panel_is_marked_utc(): void
    {
        $this->actingAs($this->admin);

        $this->get('/admin/members')->assertSee('Ends (UTC)');
        $this->get('/admin/access-codes')->assertSee('Expires (UTC)')->assertSee('Created (UTC)');
        $this->get('/admin/groups')->assertSee('Checked (UTC)');
        $this->get('/admin/event-logs')->assertSee('When (UTC)');
        $this->get('/admin/access-codes/create')->assertSee('Codes expire at (UTC)');

        // Times inside event details too.
        $membership = $this->membershipOf('Sofia');
        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('extend')->table($membership->member), ['group_id' => $membership->group_id, 'lifetime' => false, 'days' => 5]);
        Livewire::test(ListEventLogs::class)
            ->assertSee('Ends at: '.BotMessages::date($membership->refresh()->ends_at ?? now()));
    }

    public function test_the_dashboard_and_menu_wording(): void
    {
        $this->actingAs($this->admin);

        $this->assertSame([AccessStats::class, GroupsMissingRights::class, MembershipsNeedingAttention::class], collect(Filament::getPanel('admin')->getWidgets())->sort()->values()->all());
        Livewire::test(AccessStats::class)->assertSee('Active members')->assertDontSee('Active accesses');

        $this->get('/admin')
            ->assertOk()
            ->assertDontSee('fi-account-widget')
            ->assertSee('Access codes')
            ->assertDontSee('Access Codes')
            ->assertSee('Event log')
            ->assertDontSee('Event Log');
    }

    public function test_the_menu_links_to_the_simulator_only_in_fake_mode(): void
    {
        $this->actingAs($this->admin);

        $this->get('/admin')->assertSee('href="'.route('simulator.show').'"', false)->assertSee('Simulator');

        config(['telegram.driver' => 'bot']);
        $this->get('/admin')->assertDontSee('href="'.route('simulator.show').'"', false);
    }
}
