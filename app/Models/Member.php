<?php

namespace App\Models;

use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * A Telegram user the bot knows about.
 *
 * @property Carbon|null $erased_at
 */
#[Fillable(['telegram_id', 'first_name', 'last_name', 'username', 'can_message', 'erased_at'])]
class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory;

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
     * Finds or creates the member from a Telegram User object and refreshes their name.
     *
     * @param  array<mixed>  $user
     */
    public static function fromTelegram(array $user): self
    {
        $id = $user['id'] ?? null;

        if (! is_int($id)) {
            throw new InvalidArgumentException('Telegram user without an id.');
        }

        $text = fn (string $key): ?string => is_string($user[$key] ?? null) ? $user[$key] : null;

        return self::query()->updateOrCreate(['telegram_id' => $id], [
            'first_name' => $text('first_name'),
            'last_name' => $text('last_name'),
            'username' => $text('username'),
        ]);
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * The admin panel shows one access per person: the demo has one group.
     *
     * @return HasOne<Membership, $this>
     */
    public function latestMembership(): HasOne
    {
        return $this->hasOne(Membership::class)->latestOfMany();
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
