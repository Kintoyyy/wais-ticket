<?php

namespace App\Policies;

use App\Models\TelcoContract;
use App\Models\User;

class TelcoContractPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, TelcoContract $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, TelcoContract $record): bool
    {
        return $user->isSupervisor();
    }

    public function delete(User $user, TelcoContract $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
