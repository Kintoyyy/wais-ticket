<?php

namespace App\Console\Commands;

use App\Enums\TicketStatus;
use App\Models\Ticket;
use App\Services\Tickets\TicketService;
use Illuminate\Console\Command;

class AutoCloseTickets extends Command
{
    protected $signature = 'tickets:auto-close {--days= : Instead of the number in Settings}';

    protected $description = 'Close tickets that have stayed resolved for a few days';

    public function handle(TicketService $tickets): int
    {
        $days = (int) ($this->option('days') ?? config('support.tickets.auto_close_days'));

        if ($days < 1) {
            return self::SUCCESS;
        }

        Ticket::where('status', TicketStatus::Resolved)
            ->where('resolved_at', '<=', now()->subDays($days))
            ->eachById(fn (Ticket $ticket) => $tickets->changeStatus($ticket, TicketStatus::Closed, null));

        return self::SUCCESS;
    }
}
