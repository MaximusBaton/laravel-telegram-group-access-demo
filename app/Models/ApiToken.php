<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A token for the API. Only its SHA-256 hash is stored.
 *
 * @property Carbon|null $last_used_at
 */
#[Fillable(['name', 'token_hash', 'last_used_at'])]
class ApiToken extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return array{0: self, 1: string} The stored token and the plain value, to be shown once
     */
    public static function issue(string $name): array
    {
        $plain = 'gat_'.Str::random(40);

        return [self::query()->create(['name' => $name, 'token_hash' => hash('sha256', $plain)]), $plain];
    }

    public static function findByPlain(string $plain): ?self
    {
        return self::query()->where('token_hash', hash('sha256', $plain))->first();
    }
}
