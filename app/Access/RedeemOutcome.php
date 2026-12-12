<?php

namespace App\Access;

enum RedeemOutcome
{
    case Granted;
    case Extended;
    case MadeLifetime;
    case AlreadyLifetime;
    case Invalid;
    case TooManyAttempts;
}
