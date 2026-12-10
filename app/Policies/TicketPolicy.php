<?php

namespace App\Policies;

use App\Models\Ticket;
use App\Models\User;

class TicketPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff() || $user->isTelcoUser();
    }

    public function view(User $user, Ticket $ticket): bool
    {
        return $user->isStaff() || ($user->isTelcoUser() && $ticket->telco_id === $user->telco_id);
    }

    public function create(User $user): bool
    {
        return $user->isStaff() || $user->isTelcoUser();
    }

    public function reply(User $user, Ticket $ticket): bool
    {
        return $this->view($user, $ticket) && $ticket->merged_into_id === null;
    }

    public function update(User $user, Ticket $ticket): bool
    {
        return $user->isStaff();
    }

    /** Tickets are a record of what happened, so only admins may delete one, to clear out tests. */
    public function delete(User $user, Ticket $ticket): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
