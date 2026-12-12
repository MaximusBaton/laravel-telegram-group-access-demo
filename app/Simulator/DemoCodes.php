<?php

namespace App\Simulator;

/**
 * Single-use codes with known values, created by the demo seeder and listed in the README.
 */
final class DemoCodes
{
    public const JOIN = 'DEMO-JOIN-30';

    public const RETURN = 'DEMO-RETURN-30';

    public static function link(string $code): string
    {
        return 'https://t.me/'.config('telegram.bot_username').'?start='.$code;
    }
}
