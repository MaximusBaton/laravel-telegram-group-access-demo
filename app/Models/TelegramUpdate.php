<?php

namespace App\Models;

use App\Enums\UpdateStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An update received from Telegram, stored before it is processed.
 *
 * @property array<string, mixed> $payload
 * @property UpdateStatus $status
 * @property Carbon|null $processed_at
 */
#[Fillable(['update_id', 'type', 'from_id', 'subject_id', 'payload', 'status', 'error', 'processed_at'])]
class TelegramUpdate extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'update_id' => 'integer',
            'from_id' => 'integer',
            'subject_id' => 'integer',
            'payload' => 'array',
            'status' => UpdateStatus::class,
            'processed_at' => 'datetime',
        ];
    }
}
