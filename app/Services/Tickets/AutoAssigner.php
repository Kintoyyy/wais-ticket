<?php

namespace App\Services\Tickets;

use App\Enums\Role;
use App\Models\IssueType;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class AutoAssigner
{
    /** The issue type's fixed person if available, otherwise its team's least busy available member. */
    public function pick(?IssueType $issueType): ?User
    {
        if ($issueType === null || ! config('support.tickets.auto_assign')) {
            return null;
        }

        if ($issueType->default_assignee_id) {
            $person = $this->available()->find($issueType->default_assignee_id);

            if ($person) {
                return $person;
            }
        }

        return $issueType->team_id ? $this->leastBusy($issueType->team_id) : null;
    }

    private function leastBusy(int $teamId): ?User
    {
        // Locking the team makes simultaneous tickets take turns, so they don't all pick one person.
        Team::whereKey($teamId)->lockForUpdate()->first();

        // Workload spans every company, even when a telco user filing a ticket can only see their own.
        return $this->available()
            ->whereHas('teams', fn (Builder $q) => $q->whereKey($teamId))
            ->withCount(['assignedTickets as active_count' => fn (Builder $q) => $q->withoutGlobalScope('telco')->active()])
            ->withMax(['assignedTickets as last_assigned_ticket' => fn (Builder $q) => $q->withoutGlobalScope('telco')], 'id')
            ->orderBy('active_count')
            ->orderByRaw('COALESCE(last_assigned_ticket, 0)')
            ->orderBy('id')
            ->first();
    }

    private function available(): Builder
    {
        return User::query()
            ->whereNull('telco_id')
            ->whereIn('role', Role::staff())
            ->where('is_active', true)
            ->where('is_available', true);
    }
}
