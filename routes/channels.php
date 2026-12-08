<?php

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', fn (User $user, int $id) => $user->canUseApp() && $user->id === $id);

Broadcast::channel('ticket.{ticket}', fn (User $user, Ticket $ticket) => $user->canUseApp() && $user->can('view', $ticket));

// Also hears about internal notes.
Broadcast::channel('ticket.{ticket}.staff', fn (User $user, Ticket $ticket) => $user->canUseApp() && $user->isStaff());
