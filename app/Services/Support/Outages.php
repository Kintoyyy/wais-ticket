<?php

namespace App\Services\Support;

use App\Enums\CloseReason;
use App\Enums\OutageStatus;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\Outage;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One problem behind many tickets, so one update reaches all of them. */
class Outages
{
    public function __construct(private TicketService $tickets) {}

    /** @param  list<int>  $ticketIds */
    public function open(string $title, string $update, array $ticketIds, User $actor): Outage
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($title, $update, $ticketIds, $actor): Outage {
            $outage = Outage::create(['title' => $title, 'status' => OutageStatus::Investigating, 'created_by_id' => $actor->id]);
            $this->link($outage, $ticketIds);
            $this->post($outage, OutageStatus::Investigating, $update, $actor);

            return $outage;
        });
    }

    /** The tickets being added get the latest update straight away. @param list<int> $ticketIds */
    public function addTickets(Outage $outage, array $ticketIds, User $actor): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($outage, $ticketIds, $actor): void {
            $added = $this->link($outage, $ticketIds);
            $latest = $outage->updates()->latest('id')->first();

            if ($latest && $outage->status !== OutageStatus::Resolved) {
                $this->checkNamesNobody($outage, $latest->body);
                $added->each(fn (Ticket $ticket) => $this->tickets->reply($ticket, $actor, $latest->body, false, TicketSource::Staff));
            }
        });
    }

    public function post(Outage $outage, OutageStatus $status, string $body, User $actor): void
    {
        $this->authorize($actor);
        $this->checkNamesNobody($outage, $body);

        DB::transaction(function () use ($outage, $status, $body, $actor): void {
            $outage->updates()->create(['user_id' => $actor->id, 'status' => $status, 'body' => $body]);
            $outage->update(['status' => $status, 'resolved_at' => $status === OutageStatus::Resolved ? ($outage->resolved_at ?? now()) : null]);

            foreach ($this->openTickets($outage) as $ticket) {
                $this->tickets->reply($ticket, $actor, $body, false, TicketSource::Staff);

                if ($status === OutageStatus::Resolved) {
                    $this->tickets->changeStatus($ticket, TicketStatus::Resolved, $actor, CloseReason::Fixed);
                }
            }
        });
    }

    /** @return Collection<int, Ticket> */
    public function openTickets(Outage $outage): Collection
    {
        return $outage->tickets()->active()->whereNull('merged_into_id')->get();
    }

    /** @param  list<int>  $ticketIds */
    private function link(Outage $outage, array $ticketIds): Collection
    {
        $tickets = Ticket::active()->whereNull('merged_into_id')->whereKey($ticketIds)
            ->where(fn ($query) => $query->whereNull('outage_id')->orWhere('outage_id', '!=', $outage->id))->get();
        $tickets->each->update(['outage_id' => $outage->id]);

        return $tickets;
    }

    /** The same words go to every company, so they must not reveal who else is affected. */
    private function checkNamesNobody(Outage $outage, string $body): void
    {
        $companies = $outage->tickets()->with('telco')->get()->pluck('telco')->unique('id');

        if ($companies->count() < 2) {
            return;
        }

        foreach ($companies as $telco) {
            foreach ([$telco->name, $telco->code] as $name) {
                if (preg_match('/(?<![\pL\pN])'.preg_quote($name, '/').'(?![\pL\pN])/iu', $body)) {
                    throw ValidationException::withMessages(['body' => "This goes to {$companies->count()} companies, so it can't mention {$name}."]);
                }
            }
        }
    }

    private function authorize(User $actor): void
    {
        if (! $actor->isStaff()) {
            throw new AuthorizationException;
        }
    }
}
