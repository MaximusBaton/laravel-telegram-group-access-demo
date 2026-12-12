<?php

namespace App\Simulator;

use App\Telegram\BotMessages;

/**
 * Single-use codes with known values, created by the demo seeder and listed in the README.
 */
final class DemoCodes
{
    public const JOIN = 'DEMO-JOIN-30';

    public const RETURN = 'DEMO-RETURN-30';

    public static function link(string $code): string
    {
        return BotMessages::startLink($code);
    }
}
