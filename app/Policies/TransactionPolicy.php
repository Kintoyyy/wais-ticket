<?php

namespace App\Policies;

use App\Models\Transaction;
use App\Models\User;

/** Money is for admins only. */
class TransactionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() && $user->is_active && ! $user->temporary_password_until && $user->hasVerifiedEmail();
    }

    public function view(User $user, Transaction $record): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Transaction $record): bool
    {
        return $this->viewAny($user) && $record->voided_at === null;
    }

    public function delete(User $user, Transaction $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
