<?php

namespace App\Jobs;

use App\Models\Ticket;
use App\Services\Pager\Pager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Starts or stops phones ringing as soon as a ticket changes. The check every minute covers for it if it fails. */
class CheckPager implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    public int $timeout = 80;

    public function __construct(public int $ticketId)
    {
        $this->onQueue('alerts')->afterCommit();
    }

    public function handle(Pager $pager): void
    {
        $ticket = Ticket::find($this->ticketId);

        if ($ticket && ! $pager->check($ticket)) {
            $this->release(5);
        }
    }
}
