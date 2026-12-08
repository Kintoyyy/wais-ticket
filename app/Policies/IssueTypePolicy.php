<?php

namespace App\Policies;

use App\Models\IssueType;
use App\Models\User;

class IssueTypePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, IssueType $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, IssueType $record): bool
    {
        return $user->isSupervisor();
    }

    public function delete(User $user, IssueType $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
