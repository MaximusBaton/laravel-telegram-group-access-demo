<?php

namespace App\Enums;

enum ReminderKind: string
{
    case ThreeDays = '3d';
    case OneDay = '1d';
}
