<?php

namespace App\Policies;

use App\Models\OnCallShift;
use App\Models\User;

class OnCallShiftPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, OnCallShift $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, OnCallShift $record): bool
    {
        return $user->isSupervisor();
    }

    public function delete(User $user, OnCallShift $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
