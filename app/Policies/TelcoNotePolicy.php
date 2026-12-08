<?php

namespace App\Policies;

use App\Enums\NoteCategory;
use App\Models\TelcoNote;
use App\Models\User;

class TelcoNotePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff() || $user->isTelcoUser();
    }

    public function view(User $user, TelcoNote $note): bool
    {
        if ($note->category === NoteCategory::Commercial) {
            return $user->isSupervisor();
        }

        return $user->isStaff() || ($user->isTelcoUser() && $note->is_shared && $note->telco_id === $user->telco_id);
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, TelcoNote $note): bool
    {
        return $user->isStaff() && $this->view($user, $note);
    }

    public function delete(User $user, TelcoNote $note): bool
    {
        return $user->isSupervisor() || ($user->isStaff() && $note->owner_id === $user->id);
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSupervisor();
    }
}
