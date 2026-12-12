<?php

namespace App\Filament\Widgets;

use App\Access\MembershipQueries;
use App\Models\Group;
use App\Models\Membership;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class AccessStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $attention = MembershipQueries::needsAttention(Membership::query())->count()
            + Group::query()->get()->filter(fn (Group $group) => $group->missingRights() !== [])->count();

        return [
            Stat::make('Active accesses', MembershipQueries::active(Membership::query())->count()),
            Stat::make('Ending within 7 days', MembershipQueries::endingWithinDays(Membership::query(), 7)->count()),
            Stat::make('Needs attention', $attention)
                ->description($attention === 0 ? 'Nothing to do' : 'See the lists below')
                ->color($attention === 0 ? 'success' : 'danger'),
        ];
    }
}
