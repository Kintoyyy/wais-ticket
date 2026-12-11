<?php

namespace App\Console\Commands;

use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\Escalation;
use App\Models\Ticket;
use App\Notifications\StaffAlert;
use App\Services\Mail\TicketEmail;
use App\Services\Support\OnCall;
use App\Services\Support\SlaClock;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

class CheckSla extends Command
{
    protected $signature = 'tickets:check-sla';

    protected $description = 'Warn staff about tickets that are nearly late or late';

    public function handle(SlaClock $clock, OnCall $onCall): int
    {
        Ticket::active()->where('status', '!=', TicketStatus::WaitingTelco)->with(['assignee', 'telco', 'site', 'asset', 'requester'])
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
        // Automated monitoring tickets don't have a customer waiting for a reply once staff acknowledge them.
        $needsReply = ! $ticket->first_responded_at && ! ($ticket->source === TicketSource::LibreNms && $ticket->acknowledged_at !== null);

        if ($needsReply) {
            if ($times['response_due']->isPast()) {
                $this->raise(
                    $ticket,
                    'response_late',
                    'Late: nobody has replied yet',
                    $everyone,
                    urgent: true,
                    email: true,
                    mailBody: "Reply was due {$times['response_due']->diffForHumans()}. No staff reply has been sent yet.",
                );

                $round = (int) floor($times['response_due']->diffInMinutes(now()) / max(1, config('support.late.repeat_minutes')));

                if ($urgent && $round >= 1 && $round <= config('support.late.repeats')) {
                    // Bell and Telegram only; the first late notice already emailed everyone.
                    $this->raise($ticket, "response_late_{$round}", 'Still no reply', $everyone, urgent: true, email: false);
                }
            } elseif ($times['response_warn']->isPast()) {
                // Early warnings stay in the bell and Telegram rather than emailing.
                $this->raise($ticket, 'response_warning', 'Reply due soon', $warn, urgent: $urgent, email: false);
            }
        }

        if ($times['resolve_due']->isPast()) {
            $this->raise(
                $ticket,
                'resolve_late',
                'Late: not fixed yet',
                $everyone,
                urgent: true,
                email: true,
                mailBody: "Fix was due {$times['resolve_due']->diffForHumans()}. This ticket is still open.",
            );
        } elseif ($times['resolve_warn']->isPast()) {
            $this->raise($ticket, 'resolve_warning', 'Fix due soon', $warn, urgent: $urgent, email: false);
        }
    }

    private function raise(Ticket $ticket, string $kind, string $title, Collection $people, bool $urgent, bool $email, ?string $mailBody = null): void
    {
        if (! Escalation::firstOrCreate(['ticket_id' => $ticket->id, 'kind' => $kind])->wasRecentlyCreated) {
            return;
        }

        Notification::send($people->unique('id'), new StaffAlert(
            title: "{$title}: {$ticket->number}",
            body: "{$ticket->telco->name} · {$ticket->subject} · {$ticket->severity->getLabel()}",
            url: url("/admin/tickets/{$ticket->id}"),
            urgent: $urgent,
            email: $email,
            ticketId: $ticket->id,
            subject: TicketEmail::subject($ticket),
            heading: $ticket->subject,
            mailBody: $mailBody,
            thread: TicketEmail::thread($ticket->id),
            preview: "{$title} · {$ticket->telco->name} · {$ticket->severity->getLabel()}",
            badge: $title,
            meta: TicketEmail::meta($ticket),
            details: TicketEmail::description($ticket),
            latest: TicketEmail::latestUpdate($ticket),
            button: 'Open ticket',
        ));
    }
}
