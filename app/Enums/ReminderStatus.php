<?php

namespace App\Enums;

enum ReminderStatus: string
{
    case Sent = 'sent';
    case Undeliverable = 'undeliverable';
    case Skipped = 'skipped';
}
