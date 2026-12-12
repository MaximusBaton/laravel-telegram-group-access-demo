<?php

namespace App\Models;

use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property ReminderKind $kind
 * @property Carbon $ends_at
 * @property ReminderStatus $status
 */
#[Fillable(['membership_id', 'kind', 'ends_at', 'status'])]
class MembershipReminder extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ReminderKind::class,
            'ends_at' => 'datetime',
            'status' => ReminderStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
