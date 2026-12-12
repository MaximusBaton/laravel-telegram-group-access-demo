<?php

namespace App\Models;

use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A person's access to a group and where they are in it. One row per person per group.
 *
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property MembershipStatus $status
 * @property GroupState $group_state
 * @property Carbon|null $removal_retry_at
 */
#[Fillable(['member_id', 'group_id', 'plan_id', 'access_code_id', 'starts_at', 'ends_at', 'status', 'group_state', 'is_group_admin', 'removal_error', 'removal_retry_at'])]
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'status' => MembershipStatus::class,
            'group_state' => GroupState::class,
            'is_group_admin' => 'boolean',
            'removal_retry_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<Group, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return BelongsTo<AccessCode, $this>
     */
    public function accessCode(): BelongsTo
    {
        return $this->belongsTo(AccessCode::class);
    }

    /**
     * @return HasMany<MembershipReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(MembershipReminder::class);
    }

    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active
            && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /**
     * In the group without valid access (R12): the admin decides what to do.
     * The owner and admins of the group are not counted: the bot does not manage them.
     */
    public function isNotOnTheList(): bool
    {
        return $this->group_state === GroupState::InGroup && ! $this->is_group_admin && ! $this->isActive();
    }
}
