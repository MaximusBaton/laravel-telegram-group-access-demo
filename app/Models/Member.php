<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A Telegram user the bot knows about.
 *
 * @property Carbon|null $erased_at
 */
#[Fillable(['telegram_id', 'first_name', 'last_name', 'username', 'can_message', 'erased_at'])]
class Member extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'telegram_id' => 'integer',
            'can_message' => 'boolean',
            'erased_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function displayName(): string
    {
        if ($this->erased_at !== null) {
            return 'Erased member #'.$this->id;
        }

        $name = trim($this->first_name.' '.$this->last_name);

        return $name !== '' ? $name : ($this->username ?? 'Member #'.$this->id);
    }
}
