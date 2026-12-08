<?php

namespace App\Policies;

use App\Models\Retainer;
use App\Models\User;

/** Money is for admins only. */
class RetainerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() && $user->is_active && ! $user->temporary_password_until && $user->hasVerifiedEmail();
    }

    public function view(User $user, Retainer $record): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Retainer $record): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, Retainer $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
