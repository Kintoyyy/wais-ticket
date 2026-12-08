<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isTelcoManager();
    }

    public function view(User $user, User $record): bool
    {
        return $this->manages($user, $record);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, User $record): bool
    {
        return $this->manages($user, $record);
    }

    /** Not their own, and a company manager cannot take over a fellow manager's account. */
    public function resetPassword(User $user, User $record): bool
    {
        return ! $user->is($record)
            && $this->manages($user, $record)
            && ($user->isAdmin() || ! $record->isTelcoManager());
    }

    /** The same people they may reset the password of. */
    public function delete(User $user, User $record): bool
    {
        return $this->resetPassword($user, $record);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function manages(User $user, User $record): bool
    {
        return $user->isAdmin()
            || ($user->isTelcoManager() && $record->isTelcoUser() && $record->telco_id === $user->telco_id);
    }
}
