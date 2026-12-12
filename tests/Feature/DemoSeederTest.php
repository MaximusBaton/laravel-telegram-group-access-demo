<?php

namespace Tests\Feature;

use App\Models\AccessCode;
use App\Models\Member;
use App\Models\Membership;
use App\Models\User;
use App\Simulator\DemoCodes;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_to_run_with_a_real_bot(): void
    {
        config(['telegram.driver' => 'bot']);

        try {
            $this->seed(DemoSeeder::class);
            $this->fail('No exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('TELEGRAM_DRIVER=fake', $e->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('access_codes', 0);
    }

    public function test_it_creates_the_demo_club(): void
    {
        $this->seed(DemoSeeder::class);

        $admin = User::query()->sole();
        $this->assertSame(DemoSeeder::ADMIN_EMAIL, $admin->email);
        $this->assertTrue(Hash::check(DemoSeeder::ADMIN_PASSWORD, $admin->password));
        $this->assertGreaterThanOrEqual(12, Member::query()->count());
        $this->assertDatabaseHas('plans', ['name' => '30 days', 'duration_days' => 30]);
        $this->assertDatabaseHas('plans', ['name' => '7-day trial', 'duration_days' => 7]);
        $this->assertDatabaseHas('plans', ['name' => 'Lifetime', 'duration_days' => null]);

        foreach ([DemoCodes::JOIN, DemoCodes::RETURN] as $code) {
            $stored = AccessCode::query()->where('code_hash', AccessCode::hash($code))->sole();
            $this->assertSame(1, $stored->max_uses);
            $this->assertTrue($stored->isUsable());
        }

        // Only hashes are stored.
        $this->assertDatabaseMissing('access_codes', ['code_hash' => DemoCodes::JOIN]);
        $this->assertSame(['none', 'active', 'expired', 'revoked'], array_values(array_intersect(
            ['none', 'active', 'expired', 'revoked'],
            Membership::query()->pluck('status')->map->value->unique()->all(),
        )));
    }
}
