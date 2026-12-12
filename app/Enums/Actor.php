<?php

namespace App\Enums;

/**
 * Who caused an event: the bot (including scheduled tasks), an admin or an external system via the API.
 */
enum Actor: string
{
    case Bot = 'bot';
    case Admin = 'admin';
    case Api = 'api';
}
