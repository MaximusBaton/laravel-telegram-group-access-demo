<?php

namespace App\Models;

use Database\Factories\GroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A private Telegram group the bot manages.
 *
 * @property Carbon|null $rights_checked_at
 */
#[Fillable(['chat_id', 'title', 'bot_status', 'can_invite_users', 'can_restrict_members', 'invite_link', 'rights_checked_at'])]
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'can_invite_users' => 'boolean',
            'can_restrict_members' => 'boolean',
            'rights_checked_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Plan, $this>
     */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class);
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Admin rights the bot needs in the group but does not have.
     *
     * @return list<string>
     */
    public function missingRights(): array
    {
        $missing = [];

        if ($this->bot_status !== 'administrator') {
            $missing[] = 'administrator';
        }

        if (! $this->can_invite_users) {
            $missing[] = 'can_invite_users';
        }

        if (! $this->can_restrict_members) {
            $missing[] = 'can_restrict_members';
        }

        return $missing;
    }
}
