<?php

namespace App\Policies;

use App\Models\TelcoContact;
use App\Models\User;

class TelcoContactPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff() || $user->isTelcoManager();
    }

    public function view(User $user, TelcoContact $record): bool
    {
        return $user->isStaff() || $this->manages($user, $record);
    }

    public function create(User $user): bool
    {
        return $user->isStaff() || $user->isTelcoManager();
    }

    public function update(User $user, TelcoContact $record): bool
    {
        return $user->isStaff() || $this->manages($user, $record);
    }

    public function delete(User $user, TelcoContact $record): bool
    {
        return $user->isSupervisor();
    }

    /** A manager can't delete contacts themselves, and can't ask about the ones we added. */
    public function askToDelete(User $user, TelcoContact $record): bool
    {
        return $this->manages($user, $record) && $record->added_by_company && ! $record->delete_asked_at;
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }

    private function manages(User $user, TelcoContact $record): bool
    {
        return $user->isTelcoManager() && $record->telco_id === $user->telco_id;
    }
}
