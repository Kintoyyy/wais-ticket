<?php

namespace App\Policies;

use App\Models\CannedReply;
use App\Models\User;

class CannedReplyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, CannedReply $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isSupervisor();
    }

    public function update(User $user, CannedReply $record): bool
    {
        return $user->isSupervisor();
    }

    public function delete(User $user, CannedReply $record): bool
    {
        return $user->isSupervisor();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
