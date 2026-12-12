<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A code that gives access to a plan. Only its hash and last 4 characters are stored.
 *
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 */
#[Fillable(['plan_id', 'code_hash', 'last_four', 'max_uses', 'used_count', 'expires_at', 'revoked_at'])]
class AccessCode extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_uses' => 'integer',
            'used_count' => 'integer',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
