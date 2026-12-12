<?php

namespace App\Enums;

enum MembershipStatus: string
{
    case Active = 'active';
    case Expired = 'expired';
    case Revoked = 'revoked';

    // Someone we saw in the group who was never given access (R12).
    case None = 'none';
}
