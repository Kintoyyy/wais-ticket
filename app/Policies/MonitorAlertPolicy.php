<?php

namespace App\Policies;

use App\Models\MonitorAlert;
use App\Models\User;

class MonitorAlertPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, MonitorAlert $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, MonitorAlert $record): bool
    {
        return false;
    }

    public function delete(User $user, MonitorAlert $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
