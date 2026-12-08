<?php

namespace App\Policies;

use App\Models\LibrenmsConnection;
use App\Models\User;

class LibrenmsConnectionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, LibrenmsConnection $record): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, LibrenmsConnection $record): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, LibrenmsConnection $record): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
