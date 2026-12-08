<?php

namespace App\Policies;

use App\Models\MonthlyReport;
use App\Models\User;

class MonthlyReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff() || $user->isTelcoManager();
    }

    /** Company managers see a report only once we have shared it. */
    public function view(User $user, MonthlyReport $report): bool
    {
        if (! $user->is_active || $user->temporary_password_until || ! $user->hasVerifiedEmail()) {
            return false;
        }

        return $user->isStaff() || ($user->isTelcoManager() && $report->telco_id === $user->telco_id && $report->shared_at !== null);
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, MonthlyReport $report): bool
    {
        return $user->isSupervisor() && $report->shared_at === null;
    }

    public function delete(User $user, MonthlyReport $report): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
