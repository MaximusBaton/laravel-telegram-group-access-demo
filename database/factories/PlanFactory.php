<?php

namespace Database\Factories;

use App\Models\Group;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Plan>
 */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'name' => '30 days',
            'duration_days' => 30,
            'is_active' => true,
        ];
    }

    public function days(int $days): static
    {
        return $this->state(['name' => "{$days} days", 'duration_days' => $days]);
    }

    public function lifetime(): static
    {
        return $this->state(['name' => 'Lifetime', 'duration_days' => null]);
    }
}
