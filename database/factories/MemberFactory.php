<?php

namespace Database\Factories;

use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Member>
 */
class MemberFactory extends Factory
{
    protected $model = Member::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'telegram_id' => fake()->unique()->numberBetween(100000000, 999999999),
            'first_name' => fake()->randomElement(['Anna', 'Alex', 'Maria', 'Daniel', 'Emma', 'Martin']),
            'last_name' => null,
            'username' => null,
            'can_message' => true,
        ];
    }
}
