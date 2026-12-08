<?php

namespace App\Console\Commands;

use App\Enums\Severity;
use App\Enums\TicketStatus;
use App\Models\Escalation;
use App\Models\Ticket;
use App\Notifications\StaffAlert;
use App\Services\Support\OnCall;
use App\Services\Support\SlaClock;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

class CheckSla extends Command
{
    protected $signature = 'tickets:check-sla';

    protected $description = 'Warn staff about tickets that are nearly late or late';

    /** An urgent ticket nobody has answered is raised again this often, this many times. */
    private const REPEAT_MINUTES = 15;

    private const REPEATS = 4;

    public function handle(SlaClock $clock, OnCall $onCall): int
    {
        Ticket::active()->where('status', '!=', TicketStatus::WaitingTelco)->with(['assignee', 'telco'])
            ->eachById(fn (Ticket $ticket) => $this->check($ticket, $clock, $onCall));

        return self::SUCCESS;
    }

    private function check(Ticket $ticket, SlaClock $clock, OnCall $onCall): void
    {
        $times = $clock->times($ticket);

        if (! $times) {
            return;
        }

        if (! $ticket->resolve_due_at) {
            $clock->refresh($ticket);
        }

        $urgent = in_array($ticket->severity, [Severity::S1, Severity::S2], true);
        $assignee = collect([$ticket->assignee])->filter(fn ($user) => $user?->is_active);
        // Nobody to warn, or too urgent to rely on one person.
        $warn = $urgent || $assignee->isEmpty() ? $assignee->merge($onCall->people()) : $assignee;
        $everyone = $assignee->merge($onCall->people())->merge($onCall->supervisors());

        if (! $ticket->first_responded_at) {
            if ($times['response_due']->isPast()) {
                $this->raise($ticket, 'response_late', 'Late: nobody has replied yet', $everyone, true);

                $round = (int) floor($times['response_due']->diffInMinutes(now()) / self::REPEAT_MINUTES);

                if ($urgent && $round >= 1 && $round <= self::REPEATS) {
                    $this->raise($ticket, "response_late_{$round}", 'Still no reply', $everyone, true);
                }
            } elseif ($times['response_warn']->isPast()) {
                $this->raise($ticket, 'response_warning', 'Reply due soon', $warn, $urgent);
            }
        }

        if ($times['resolve_due']->isPast()) {
            $this->raise($ticket, 'resolve_late', 'Late: not fixed yet', $everyone, true);
        } elseif ($times['resolve_warn']->isPast()) {
            $this->raise($ticket, 'resolve_warning', 'Fix due soon', $warn, $urgent);
        }
    }

    private function raise(Ticket $ticket, string $kind, string $title, Collection $people, bool $urgent): void
    {
        if (! Escalation::firstOrCreate(['ticket_id' => $ticket->id, 'kind' => $kind])->wasRecentlyCreated) {
            return;
        }

        Notification::send($people->unique('id'), new StaffAlert(
            "{$title}: {$ticket->number}",
            "{$ticket->telco->name} · {$ticket->subject} · {$ticket->severity->getLabel()}",
            url("/admin/tickets/{$ticket->id}"),
            $urgent,
        ));
    }
}
