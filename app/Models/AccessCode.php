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
#[Fillable(['plan_id', 'external_id', 'membership_id', 'code_hash', 'last_four', 'max_uses', 'used_count', 'expires_at', 'revoked_at'])]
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

    /**
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * Stores a code whose plain value is known only to the caller.
     */
    public static function createForCode(Plan $plan, string $code, int $maxUses = 1, ?\DateTimeInterface $expiresAt = null): self
    {
        return self::query()->create([
            'plan_id' => $plan->id,
            'code_hash' => self::hash($code),
            'last_four' => substr($code, -4),
            'max_uses' => $maxUses,
            'expires_at' => $expiresAt,
        ]);
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null
            && $this->used_count < $this->max_uses
            && ($this->expires_at === null || $this->expires_at->isFuture())
            && $this->plan->is_active;
    }
}
