<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's status in the simulated group, as Telegram sees it.
 */
#[Fillable(['chat_id', 'user_id', 'status'])]
class SimulatedChatMember extends Model
{
    public const IN_CHAT = ['creator', 'administrator', 'member'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'chat_id' => 'integer',
            'user_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SimulatedUser, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(SimulatedUser::class, 'user_id');
    }
}
