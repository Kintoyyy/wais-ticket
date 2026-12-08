<?php

namespace App\Policies;

use App\Models\InboundEmail;
use App\Models\User;

class InboundEmailPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, InboundEmail $record): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, InboundEmail $record): bool
    {
        return $user->isStaff();
    }

    public function delete(User $user, InboundEmail $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
