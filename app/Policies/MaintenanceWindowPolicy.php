<?php

namespace App\Policies;

use App\Models\MaintenanceWindow;
use App\Models\User;

class MaintenanceWindowPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, MaintenanceWindow $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, MaintenanceWindow $record): bool
    {
        return $user->isStaff();
    }

    public function delete(User $user, MaintenanceWindow $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
