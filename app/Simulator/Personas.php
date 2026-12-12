<?php

namespace App\Simulator;

use App\Models\SimulatedUser;

/**
 * The three fictional people you can play in the simulator.
 */
final class Personas
{
    // IDs above 2^32 on purpose: Telegram IDs are 64-bit.
    public const ALL = [
        'anna' => ['id' => 5100000001, 'first_name' => 'Anna', 'username' => 'anna_demo'],
        'alex' => ['id' => 5100000002, 'first_name' => 'Alex', 'username' => 'alex_demo'],
        'maria' => ['id' => 5100000003, 'first_name' => 'Maria', 'username' => 'maria_demo'],
    ];

    public static function user(string $key): SimulatedUser
    {
        $persona = self::ALL[$key] ?? throw new SimulatorException('Unknown persona.');

        return SimulatedUser::query()->firstOrCreate(['id' => $persona['id']], [
            'first_name' => $persona['first_name'],
            'username' => $persona['username'],
        ]);
    }
}
