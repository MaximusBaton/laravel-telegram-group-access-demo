<?php

namespace App\Access;

use App\Models\Membership;

final class RedeemResult
{
    public function __construct(
        public readonly RedeemOutcome $outcome,
        public readonly ?Membership $membership = null,
        public readonly int $retryAfterSeconds = 0,
    ) {}
}
