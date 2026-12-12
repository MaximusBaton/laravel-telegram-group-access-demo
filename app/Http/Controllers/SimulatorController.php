<?php

namespace App\Http\Controllers;

use App\Access\ScheduledTasks;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\SimulatedUser;
use App\Simulator\DemoCodes;
use App\Simulator\Personas;
use App\Simulator\SimulatedTelegram;
use App\Simulator\SimulatorException;
use App\Simulator\SimulatorReset;
use App\Simulator\SimulatorState;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Only registered with TELEGRAM_DRIVER=fake.
 */
final class SimulatorController
{
    public function __construct(private readonly SimulatedTelegram $telegram) {}

    public function show(): View
    {
        return view('simulator', [
            'personas' => Personas::ALL,
            'botUsername' => config('telegram.bot_username'),
            'codes' => [DemoCodes::JOIN => DemoCodes::link(DemoCodes::JOIN), DemoCodes::RETURN => DemoCodes::link(DemoCodes::RETURN)],
            'seeded' => SimulatorState::group() !== null,
        ]);
    }

    public function state(Request $request, SimulatorState $state): JsonResponse
    {
        return response()->json($state->for($this->persona($request)));
    }

    public function message(Request $request): JsonResponse
    {
        $text = $request->validate(['text' => ['required', 'string', 'max:4096']])['text'];

        return $this->act(fn () => $this->telegram->sendMessage($this->persona($request), trim($text)));
    }

    public function openLink(Request $request): JsonResponse
    {
        $url = $request->validate(['url' => ['required', 'string', 'max:512']])['url'];

        return $this->act(fn () => $this->telegram->openLink($this->persona($request), trim($url)));
    }

    public function leave(Request $request): JsonResponse
    {
        return $this->act(fn () => $this->telegram->leaveGroup($this->persona($request), $this->group()));
    }

    public function block(Request $request): JsonResponse
    {
        $blocked = $request->validate(['blocked' => ['required', 'boolean']])['blocked'];

        return $this->act(fn () => $this->telegram->setBlocked($this->persona($request), (bool) $blocked));
    }

    /**
     * Moves the end of the persona's access and runs what the scheduler runs, instead of waiting days.
     */
    public function fastForward(Request $request, ScheduledTasks $tasks): JsonResponse
    {
        $to = $request->validate(['to' => ['required', Rule::in(['3d', '1d', 'expired'])]])['to'];

        return $this->act(function () use ($request, $tasks, $to) {
            $member = Member::query()->where('telegram_id', $this->persona($request)->id)->first();
            $membership = $member === null ? null : Membership::query()
                ->where('member_id', $member->id)
                ->where('group_id', $this->group()->id)
                ->first();

            if ($membership === null || ! $membership->isActive()) {
                throw new SimulatorException('There is no active access to fast-forward.');
            }

            if ($membership->ends_at === null) {
                throw new SimulatorException('Lifetime access does not end.');
            }

            $membership->update(['ends_at' => match ($to) {
                '3d' => now()->addDays(3)->subMinute(),
                '1d' => now()->addDay()->subMinute(),
                default => now()->subMinute(),
            }]);

            $tasks->run();
        });
    }

    public function reset(SimulatorReset $reset): JsonResponse
    {
        $reset->run();

        return response()->json(['ok' => true]);
    }

    private function persona(Request $request): SimulatedUser
    {
        $key = $request->validate(['persona' => ['required', Rule::in(array_keys(Personas::ALL))]])['persona'];

        return Personas::user((string) $key);
    }

    private function group(): Group
    {
        return SimulatorState::group() ?? throw new SimulatorException('Run the demo seeder first.');
    }

    private function act(Closure $action): JsonResponse
    {
        try {
            $action();
        } catch (SimulatorException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }
}
