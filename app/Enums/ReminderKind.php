<?php

namespace App\Enums;

enum ReminderKind: string
{
    case ThreeDays = '3d';
    case OneDay = '1d';

    /**
     * How long before the end of access the reminder is due.
     */
    public function days(): int
    {
        return match ($this) {
            self::ThreeDays => 3,
            self::OneDay => 1,
        };
    }
}
