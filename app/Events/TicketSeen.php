<?php

namespace App\Events;

/** Tells open ticket pages that someone read the latest messages. */
class TicketSeen extends TicketChanged
{
    public function broadcastAs(): string
    {
        return 'seen';
    }
}
