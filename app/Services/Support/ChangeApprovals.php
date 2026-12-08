<?php

namespace App\Services\Support;

use App\Enums\ChangeStatus;
use App\Enums\Role;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\ChangeRequest;
use App\Models\MaintenanceWindow;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CompanyNotice;
use App\Services\Tickets\TicketService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Risky work waits for the company's manager to say yes. */
class ChangeApprovals
{
    public function __construct(private TicketService $tickets) {}

    /** @param  array<string, mixed>  $data */
    public function ask(Ticket $ticket, array $data, User $actor): ChangeRequest
    {
        if (! $actor->isStaff()) {
            throw new AuthorizationException;
        }

        $problem = match (true) {
            ! $ticket->status->isActive() => 'Reopen this ticket first.',
            $ticket->changeRequests()->where('status', ChangeStatus::Pending)->exists() => 'This ticket already has work waiting for approval.',
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages(['title' => $problem]);
        }

        return DB::transaction(function () use ($ticket, $data, $actor): ChangeRequest {
            $change = $ticket->changeRequests()->create([
                ...Arr::only($data, ['title', 'risk', 'plan', 'rollback_plan', 'starts_at', 'ends_at']),
                'telco_id' => $ticket->telco_id,
                'created_by_id' => $actor->id,
                'status' => ChangeStatus::Pending,
            ]);

            $this->tickets->reply($ticket, $actor, "We need your manager's approval before we do this: {$change->title}\n\nWhat we'll do:\n{$change->plan}\n\nIf it goes wrong:\n{$change->rollback_plan}", false, TicketSource::Staff);
            $this->tickets->changeStatus($ticket, TicketStatus::WaitingTelco, $actor);

            $managers = User::where('telco_id', $ticket->telco_id)->where('role', Role::TelcoManager)->where('is_active', true)->whereNotNull('email_verified_at')->get();
            Notification::send($managers, new CompanyNotice("[{$ticket->number}] Your approval is needed", "We'd like to do this: {$change->title}\n\nPlease read the plan, then approve or decline it.", url("/portal/tickets/{$ticket->id}"), 'Read the plan'));

            return $change;
        });
    }

    /** The company's manager answers in the portal. */
    public function decide(ChangeRequest $change, bool $approve, ?string $note, User $actor): void
    {
        $this->settle($change, $approve, $note, $actor, $actor->name, TicketSource::Portal, $actor->isTelcoManager());
    }

    /** A supervisor records what the manager told us by phone or chat. */
    public function recordAnswer(ChangeRequest $change, bool $approve, string $managerName, ?string $note, User $actor): void
    {
        $this->settle($change, $approve, $note, $actor, $managerName, TicketSource::Staff, $actor->isSupervisor());
    }

    public function cancel(ChangeRequest $change, User $actor): void
    {
        if ($actor->cannot('cancel', $change)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($change, $actor): void {
            $change->update(['status' => ChangeStatus::Cancelled]);
            $this->tickets->reply($change->ticket, $actor, "We won't be doing this after all: {$change->title}", false, TicketSource::Staff);

            if ($change->ticket->status === TicketStatus::WaitingTelco) {
                $this->tickets->changeStatus($change->ticket, TicketStatus::Open, $actor);
            }
        });
    }

    private function settle(ChangeRequest $change, bool $approve, ?string $note, User $actor, string $name, TicketSource $channel, bool $allowed): void
    {
        DB::transaction(function () use ($change, $approve, $note, $actor, $name, $channel, $allowed): void {
            $change = ChangeRequest::lockForUpdate()->findOrFail($change->id);

            if (! $allowed || $actor->cannot('decide', $change)) {
                throw new AuthorizationException;
            }

            $problem = match (true) {
                ! $change->ticket->status->isActive() => 'This ticket is already closed.',
                $approve && $change->starts_at?->isPast() => 'The planned time has passed, so it needs a new one.',
                default => null,
            };

            if ($problem) {
                throw ValidationException::withMessages(['note' => $problem]);
            }

            $change->update([
                'status' => $approve ? ChangeStatus::Approved : ChangeStatus::Rejected,
                'decided_by_id' => $actor->id, 'decided_by_name' => $name, 'decision_note' => $note, 'decided_at' => now(),
            ]);

            if ($approve && $change->starts_at && $change->ends_at) {
                MaintenanceWindow::create([
                    'telco_id' => $change->telco_id, 'title' => $change->title, 'details' => $change->ticket->number,
                    'approved_by' => $name, 'starts_at' => $change->starts_at, 'ends_at' => $change->ends_at,
                ]);
            }

            $answer = ($approve ? 'Approved' : 'Not approved').($actor->isStaff() ? " by {$name}" : '');
            $this->tickets->reply($change->ticket, $actor, trim("{$answer}: {$change->title}\n\n{$note}"), false, $channel);

            if ($change->ticket->fresh()->status === TicketStatus::WaitingTelco) {
                $this->tickets->changeStatus($change->ticket, TicketStatus::Open, $actor);
            }
        });
    }
}
