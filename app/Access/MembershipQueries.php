<?php

namespace App\Access;

use App\Enums\GroupState;
use App\Enums\MembershipStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Conditions on a memberships query: the same as Membership::isActive() and the "needs attention" rules.
 * Status "none" is never counted as access.
 */
final class MembershipQueries
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function active(Builder $query): Builder
    {
        return $query->where('status', MembershipStatus::Active)
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function endingWithinDays(Builder $query, int $days): Builder
    {
        return self::active($query)->whereNotNull('ends_at')->where('ends_at', '<=', now()->addDays($days));
    }

    /**
     * R11: removal failed; R12: in the group without valid access (owner and admins excluded).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function needsAttention(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->where('group_state', GroupState::RemovalFailed)
            ->orWhere(fn (Builder $query) => $query
                ->where('group_state', GroupState::InGroup)
                ->where('is_group_admin', false)
                ->whereNot(fn (Builder $query) => self::active($query))));
    }
}
