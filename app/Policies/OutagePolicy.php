<?php

namespace App\Policies;

use App\Models\Outage;
use App\Models\User;

class OutagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Outage $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, Outage $record): bool
    {
        return $user->isStaff();
    }

    public function delete(User $user, Outage $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
