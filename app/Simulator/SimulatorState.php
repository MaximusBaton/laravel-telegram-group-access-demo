<?php

namespace App\Simulator;

use App\Models\FakeBotCall;
use App\Models\Group;
use App\Models\Member;
use App\Models\Membership;
use App\Models\SimulatedChatMember;
use App\Models\SimulatedUpdate;
use App\Models\SimulatedUser;
use App\Telegram\BotMessages;
use App\Telegram\FakeBotApi;

/**
 * What the simulator page shows for one persona.
 */
final class SimulatorState
{
    /**
     * @return array<string, mixed>
     */
    public function for(SimulatedUser $user): array
    {
        $group = self::group();

        return [
            'persona' => ['id' => $user->id, 'name' => $user->fullName(), 'blocked_bot' => $user->has_blocked_bot],
            'chat' => $this->chat($user, $group),
            'group' => $group === null ? null : [
                'title' => $group->title,
                'members' => $this->groupMembers($group, $user),
                'you_are_in' => in_array(app(SimulatedTelegram::class)->chatStatus($group->chat_id, $user->id), SimulatedChatMember::IN_CHAT, true),
            ],
            'access' => $this->access($user, $group),
            'anna_invite_link' => $this->annaInviteLink(),
        ];
    }

    /**
     * The group link the bot last sent Anna, so Alex and Maria can try it as if she forwarded it.
     */
    private function annaInviteLink(): ?string
    {
        $calls = FakeBotCall::query()
            ->where('method', 'sendMessage')
            ->where('params->chat_id', Personas::ALL['anna']['id'])
            ->orderByDesc('id')
            ->get();

        foreach ($calls as $call) {
            $url = data_get($call->params, 'reply_markup.inline_keyboard.0.0.url');

            if (is_string($url)) {
                return $url;
            }
        }

        return null;
    }

    public static function group(): ?Group
    {
        return Group::query()->where('chat_id', SimulatedTelegram::GROUP_CHAT_ID)->first();
    }

    /**
     * Your messages and the bot's, in order. Bot messages are HTML; the page keeps only safe tags.
     *
     * @return list<array<string, mixed>>
     */
    private function chat(SimulatedUser $user, ?Group $group): array
    {
        $title = $group->title ?? 'the group';
        $items = [];

        foreach (SimulatedUpdate::query()->where('user_id', $user->id)->orderBy('id')->get() as $update) {
            $text = $this->describe($update, $user, $title);

            if ($text !== null) {
                $items[] = ['at' => $update->created_at->format('Y-m-d H:i:s.u'), 'from' => $text[0], 'text' => $text[1]];
            }
        }

        $botMessages = FakeBotCall::query()
            ->where('method', 'sendMessage')
            ->where('params->chat_id', $user->id)
            ->orderBy('id')
            ->get();

        foreach ($botMessages as $call) {
            $items[] = [
                'at' => $call->created_at->format('Y-m-d H:i:s.u'),
                'from' => 'bot',
                'html' => $call->params['text'] ?? '',
                'buttons' => array_values(array_map(
                    fn (mixed $button) => ['text' => data_get($button, 'text'), 'url' => data_get($button, 'url')],
                    (array) data_get($call->params, 'reply_markup.inline_keyboard.0', []),
                )),
            ];
        }

        usort($items, fn (array $a, array $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $items;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function describe(SimulatedUpdate $update, SimulatedUser $user, string $title): ?array
    {
        $body = $update->payload[$update->type] ?? [];

        return match ($update->type) {
            'message' => ['you', (string) data_get($body, 'text')],
            'chat_join_request' => ['event', "You asked to join {$title}."],
            'my_chat_member' => ['event', data_get($body, 'new_chat_member.status') === 'kicked' ? 'You blocked the bot.' : 'You unblocked the bot.'],
            'chat_member' => ['event', match (true) {
                data_get($body, 'new_chat_member.status') === 'member' => "You joined {$title}.",
                data_get($body, 'from.id') === $user->id => "You left {$title}.",
                data_get($body, 'from.id') === FakeBotApi::BOT_ID => "The bot removed you from {$title}.",
                default => "You are no longer in {$title}.",
            }],
            default => null,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function groupMembers(Group $group, SimulatedUser $user): array
    {
        return array_values(SimulatedChatMember::query()
            ->with('user')
            ->where('chat_id', $group->chat_id)
            ->whereIn('status', SimulatedChatMember::IN_CHAT)
            ->get()
            ->sortBy(fn (SimulatedChatMember $member) => [array_search($member->status, SimulatedChatMember::IN_CHAT, true), $member->user->first_name ?? ''])
            ->map(fn (SimulatedChatMember $member) => [
                'name' => $member->user?->fullName() ?? (string) $member->user_id,
                'role' => $member->status,
                'you' => $member->user_id === $user->id,
            ])
            ->all());
    }

    /**
     * The persona's access as the bot's database sees it.
     *
     * @return array<string, mixed>|null
     */
    private function access(SimulatedUser $user, ?Group $group): ?array
    {
        $member = Member::query()->where('telegram_id', $user->id)->first();
        $membership = $member === null || $group === null ? null : Membership::query()
            ->where('member_id', $member->id)
            ->where('group_id', $group->id)
            ->first();

        if ($membership === null) {
            return null;
        }

        return [
            'status' => $membership->isActive() ? 'active' : $membership->status->value,
            'ends_at' => $membership->ends_at === null ? null : BotMessages::date($membership->ends_at),
            'lifetime' => $membership->isActive() && $membership->ends_at === null,
            'group_state' => $membership->group_state->value,
        ];
    }
}
