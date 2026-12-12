<?php

namespace App\Models;

use App\Enums\Actor;
use App\Enums\EventType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The event log: what happened, to whom, when and who did it.
 *
 * @property EventType $type
 * @property Actor $actor
 * @property array<string, mixed>|null $data
 */
#[Fillable(['type', 'actor', 'user_id', 'group_id', 'member_id', 'membership_id', 'data'])]
class EventLog extends Model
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
            'type' => EventType::class,
            'actor' => Actor::class,
            'data' => 'array',
        ];
    }

    /**
     * @param  array<string, mixed>  $data  Details without personal data
     */
    public static function record(
        EventType $type,
        Actor $actor,
        ?Membership $membership = null,
        ?Member $member = null,
        ?Group $group = null,
        array $data = [],
        ?User $user = null,
    ): self {
        return self::query()->create([
            'type' => $type,
            'actor' => $actor,
            'user_id' => $user?->id,
            'membership_id' => $membership?->id,
            'member_id' => $member->id ?? $membership?->member_id,
            'group_id' => $group->id ?? $membership?->group_id,
            'data' => $data === [] ? null : $data,
        ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Group, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<Membership, $this>
     */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }
}
