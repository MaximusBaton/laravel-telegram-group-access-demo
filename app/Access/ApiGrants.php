<?php

namespace App\Access;

use App\Enums\Actor;
use App\Enums\EventType;
use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\Plan;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Access granted by an external system: a personal single-use link per external_id.
 */
final class ApiGrants
{
    public function __construct(private readonly AccessGrants $grants) {}

    /**
     * The same external_id always gets the same link and never a second grant.
     *
     * @return array{0: AccessCode, 1: bool} The grant's code and whether it was created now
     */
    public function grant(string $externalId, Plan $plan): array
    {
        $existing = AccessCode::query()->where('external_id', $externalId)->first();

        if ($existing !== null) {
            return [$this->sameGrant($existing, $plan), false];
        }

        try {
            $code = DB::transaction(function () use ($externalId, $plan) {
                $code = AccessCode::createForCode($plan, $this->codeFor($externalId));
                $code->update(['external_id' => $externalId]);
                EventLog::record(EventType::GrantCreated, Actor::Api, group: $plan->group, data: [
                    'plan' => $plan->name,
                    'code_last_four' => $code->last_four,
                ]);

                return $code;
            });
        } catch (UniqueConstraintViolationException) {
            // The same request arrived twice at the same moment.
            return [$this->sameGrant(AccessCode::query()->where('external_id', $externalId)->firstOrFail(), $plan), false];
        }

        return [$code, true];
    }

    /**
     * An unused link stops working; a used one loses its access and the person leaves the group.
     * Repeating it changes nothing.
     */
    public function revoke(string $externalId): bool
    {
        return DB::transaction(function () use ($externalId) {
            $code = AccessCode::query()->where('external_id', $externalId)->lockForUpdate()->first();

            if ($code === null) {
                return false;
            }

            if ($code->revoked_at === null) {
                $code->update(['revoked_at' => now()]);
                EventLog::record(EventType::GrantRevoked, Actor::Api, group: $code->plan->group, data: ['code_last_four' => $code->last_four]);
            }

            if ($code->membership !== null) {
                $this->grants->revoke($code->membership, Actor::Api);
            }

            return true;
        });
    }

    /**
     * The link has to be the same on every repeat, but codes are stored only as hashes:
     * the code is derived from the external_id with the app key instead.
     */
    public function codeFor(string $externalId): string
    {
        $mac = hash_hmac('sha256', 'api-grant:'.$externalId, (string) config('app.key'), true);

        return 'g'.substr(rtrim(strtr(base64_encode($mac), '+/', '-_'), '='), 0, 31);
    }

    private function sameGrant(AccessCode $existing, Plan $plan): AccessCode
    {
        if ($existing->plan_id !== $plan->id) {
            throw new GrantConflict('This external_id is already used for another plan.');
        }

        if ($existing->revoked_at !== null) {
            throw new GrantConflict('This grant was revoked. Use a new external_id.');
        }

        if (! hash_equals($existing->code_hash, AccessCode::hash($this->codeFor($existing->external_id ?? '')))) {
            throw new GrantConflict('The link for this grant cannot be shown again because APP_KEY has changed.');
        }

        return $existing;
    }
}
