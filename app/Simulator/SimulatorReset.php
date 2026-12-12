<?php

namespace App\Simulator;

use App\Models\AccessCode;
use App\Models\EventLog;
use App\Models\FakeBotCall;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\SimulatedChatMember;
use App\Models\SimulatedUpdate;
use App\Models\SimulatedUser;
use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Puts Anna, Alex, Maria and the two demo codes back as the seeder left them. Nothing else is touched.
 */
final class SimulatorReset
{
    public function run(): void
    {
        $telegramIds = array_column(Personas::ALL, 'id');

        DB::transaction(function () use ($telegramIds) {
            $memberIds = Member::query()->whereIn('telegram_id', $telegramIds)->pluck('id');
            $membershipIds = Membership::query()->whereIn('member_id', $memberIds)->pluck('id');

            // The bot's side.
            EventLog::query()->whereIn('member_id', $memberIds)->orWhereIn('membership_id', $membershipIds)->delete();
            Membership::query()->whereIn('id', $membershipIds)->delete();
            Member::query()->whereIn('id', $memberIds)->delete();
            TelegramUpdate::query()->whereIn('from_id', $telegramIds)->orWhereIn('subject_id', $telegramIds)->delete();

            // Telegram's side.
            SimulatedUpdate::query()->whereIn('user_id', $telegramIds)->delete();
            FakeBotCall::query()->whereIn('params->chat_id', $telegramIds)->orWhereIn('params->user_id', $telegramIds)->delete();
            SimulatedChatMember::query()->whereIn('user_id', $telegramIds)->delete();
            SimulatedUser::query()->whereIn('id', $telegramIds)->update(['has_blocked_bot' => false]);

            $this->resetCodes();
        });

        foreach ($telegramIds as $telegramId) {
            RateLimiter::clear('code-attempts:'.$telegramId);
        }
    }

    private function resetCodes(): void
    {
        foreach ([DemoCodes::JOIN, DemoCodes::RETURN] as $code) {
            $stored = AccessCode::query()->where('code_hash', AccessCode::hash($code))->first();

            if ($stored !== null) {
                $stored->update(['used_count' => 0, 'max_uses' => 1, 'revoked_at' => null, 'expires_at' => null]);

                continue;
            }

            $plan = Plan::query()
                ->whereHas('group', fn ($query) => $query->where('chat_id', SimulatedTelegram::GROUP_CHAT_ID))
                ->orderByRaw('duration_days = 30 desc')
                ->first();

            if ($plan !== null) {
                AccessCode::createForCode($plan, $code);
            }
        }
    }
}
