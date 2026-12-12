<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Plan;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

final class AccessCodeGenerator
{
    // Telegram /start parameters allow A-Z, a-z, 0-9, _ and -. Look-alike characters are left out.
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    private const LENGTH = 16;

    /**
     * Creates codes and returns their plain values. They are not stored or logged anywhere:
     * the caller shows them once.
     *
     * @return list<string>
     */
    public function create(Plan $plan, int $count, int $maxUses, ?DateTimeInterface $expiresAt, User $admin): array
    {
        return DB::transaction(function () use ($plan, $count, $maxUses, $expiresAt, $admin) {
            $codes = [];

            for ($i = 0; $i < $count; $i++) {
                $code = $this->random();
                AccessCode::createForCode($plan, $code, $maxUses, $expiresAt);
                $codes[] = $code;
            }

            EventLog::record(EventType::CodesCreated, Actor::Admin, group: $plan->group, data: [
                'plan' => $plan->name,
                'count' => $count,
                'max_uses' => $maxUses,
            ], user: $admin);

            return $codes;
        });
    }

    public function revoke(AccessCode $code, User $admin): void
    {
        if ($code->revoked_at !== null) {
            return;
        }

        $code->update(['revoked_at' => now()]);
        EventLog::record(EventType::CodeRevoked, Actor::Admin, group: $code->plan->group, data: ['code_last_four' => $code->last_four], user: $admin);
    }

    private function random(): string
    {
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
