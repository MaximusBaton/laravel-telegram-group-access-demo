<?php

namespace Database\Factories;

use App\Models\Group;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Group>
 */
class GroupFactory extends Factory
{
    protected $model = Group::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'chat_id' => -1001000000000 - fake()->unique()->numberBetween(1, 999999),
            'title' => 'Sample Members Club',
            'bot_status' => 'administrator',
            'can_invite_users' => true,
            'can_restrict_members' => true,
            'invite_link' => 'https://t.me/+'.fake()->regexify('[A-Za-z0-9]{16}'),
            'rights_checked_at' => now(),
        ];
    }
}
