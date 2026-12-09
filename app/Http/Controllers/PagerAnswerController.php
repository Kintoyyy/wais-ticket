<?php

namespace App\Http\Controllers;

use App\Models\PagerCall;
use App\Services\Tickets\TicketService;
use Illuminate\Http\Response;

/** Someone pressed "I'm on it" on their phone. They aren't signed in there, so the signed address says who it is. */
class PagerAnswerController
{
    public function __invoke(PagerCall $call, TicketService $tickets): Response
    {
        $user = $call->user;
        abort_unless($user->isStaff() && $user->is_active && ! $user->trashed(), 403);

        // An old alert says nothing about a problem that came back later.
        if (! $call->stopped_at) {
            $tickets->acknowledge($call->ticket, $user);
        }

        return response()->noContent();
    }
}
