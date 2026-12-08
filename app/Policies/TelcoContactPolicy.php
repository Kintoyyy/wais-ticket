<?php

namespace App\Policies;

use App\Models\TelcoContact;
use App\Models\User;

class TelcoContactPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, TelcoContact $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, TelcoContact $record): bool
    {
        return $user->isStaff();
    }

    public function delete(User $user, TelcoContact $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
