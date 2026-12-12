<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A Bot API call recorded by the fake driver.
 *
 * @property array<string, mixed> $params
 */
#[Fillable(['method', 'params'])]
class FakeBotCall extends Model
{
    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'params' => 'array',
        ];
    }
}
