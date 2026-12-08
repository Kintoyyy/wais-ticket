<?php

namespace App\Policies;

use App\Enums\ChangeStatus;
use App\Models\ChangeRequest;
use App\Models\User;

class ChangeRequestPolicy
{
    public function view(User $user, ChangeRequest $change): bool
    {
        return $user->isStaff() || ($user->isTelcoUser() && $change->telco_id === $user->telco_id);
    }

    /** Only the company's own manager. A supervisor may record an answer they gave us another way. */
    public function decide(User $user, ChangeRequest $change): bool
    {
        return $change->status === ChangeStatus::Pending
            && (($user->isTelcoManager() && $change->telco_id === $user->telco_id) || $user->isSupervisor());
    }

    public function cancel(User $user, ChangeRequest $change): bool
    {
        return $user->isStaff() && in_array($change->status, [ChangeStatus::Pending, ChangeStatus::Approved], true);
    }
}
