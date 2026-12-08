<?php

namespace App\Policies;

use App\Models\Telco;
use App\Models\User;

class TelcoPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Telco $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, Telco $record): bool
    {
        return $user->isSupervisor();
    }

    /** It locks people out, so it takes an admin. */
    public function archive(User $user, Telco $record): bool
    {
        return $user->isAdmin();
    }

    /** Companies are archived, so their history is kept. */
    public function delete(User $user, Telco $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
