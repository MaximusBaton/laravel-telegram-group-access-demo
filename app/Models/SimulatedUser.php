<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A fictional Telegram account in the simulator.
 */
#[Fillable(['id', 'first_name', 'last_name', 'username', 'has_blocked_bot'])]
class SimulatedUser extends Model
{
    public $incrementing = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'has_blocked_bot' => 'boolean',
        ];
    }

    /**
     * The User object as Telegram sends it.
     *
     * @return array<string, mixed>
     */
    public function toTelegram(): array
    {
        return array_filter([
            'id' => $this->id,
            'is_bot' => false,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'username' => $this->username,
            'language_code' => 'en',
        ], fn ($value) => $value !== null);
    }

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
