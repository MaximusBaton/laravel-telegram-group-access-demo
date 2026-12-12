<?php

namespace Database\Factories;

use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Membership>
 */
class MembershipFactory extends Factory
{
    protected $model = Membership::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'plan_id' => Plan::factory(),
            'group_id' => fn (array $attributes) => Plan::query()->findOrFail((int) $attributes['plan_id'])->group_id,
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->addDays(20),
            'status' => MembershipStatus::Active,
            'group_state' => GroupState::InGroup,
        ];
    }

    public function endingIn(\DateInterval|string $interval): static
    {
        return $this->state(['ends_at' => now()->add($interval)]);
    }

    public function lifetime(): static
    {
        return $this->state(['ends_at' => null]);
    }

    public function inGroupState(GroupState $state): static
    {
        return $this->state(['group_state' => $state]);
    }
}
