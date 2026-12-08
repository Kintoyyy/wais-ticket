<?php

namespace App\Policies;

use App\Models\Holiday;
use App\Models\User;

class HolidayPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Holiday $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, Holiday $record): bool
    {
        return $user->isSupervisor();
    }

    public function delete(User $user, Holiday $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
