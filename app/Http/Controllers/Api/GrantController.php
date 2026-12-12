<?php

namespace App\Http\Controllers\Api;

use App\Access\ApiGrants;
use App\Access\GrantConflict;
use App\Models\AccessCode;
use App\Models\Plan;
use App\Telegram\BotMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * For an external system (shop, CRM, website): give access and take it back.
 */
final class GrantController
{
    public const EXTERNAL_ID = '[A-Za-z0-9._:@-]{1,191}';

    public function __construct(private readonly ApiGrants $grants) {}

    /**
     * Returns a personal link to the bot. The same external_id always gets the same answer.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'external_id' => ['required', 'string', 'regex:/^'.self::EXTERNAL_ID.'$/'],
            'plan' => ['required', 'integer'],
        ]);

        $plan = Plan::query()->whereKey($data['plan'])->where('is_active', true)->first();

        if ($plan === null) {
            throw ValidationException::withMessages(['plan' => 'There is no active plan with this ID.']);
        }

        try {
            [$code, $created] = $this->grants->grant((string) $data['external_id'], $plan);
        } catch (GrantConflict $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json($this->body($code, $plan), $created ? 201 : 200);
    }

    /**
     * Unused: the link stops working. Used: access ends and the person is removed from the group.
     */
    public function destroy(string $externalId): JsonResponse
    {
        if (! $this->grants->revoke($externalId)) {
            return response()->json(['message' => 'There is no grant with this external_id.'], 404);
        }

        return response()->json(['external_id' => $externalId, 'revoked' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(AccessCode $code, Plan $plan): array
    {
        return [
            'external_id' => $code->external_id,
            'plan' => ['id' => $plan->id, 'name' => $plan->name],
            'link' => BotMessages::startLink($this->grants->codeFor((string) $code->external_id)),
        ];
    }
}
