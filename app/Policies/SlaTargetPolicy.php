<?php

namespace App\Policies;

use App\Models\SlaTarget;
use App\Models\User;

class SlaTargetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, SlaTarget $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, SlaTarget $record): bool
    {
        return $user->isSupervisor();
    }

    public function delete(User $user, SlaTarget $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
