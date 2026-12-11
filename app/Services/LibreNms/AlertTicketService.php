<?php

namespace App\Services\LibreNms;

use App\Enums\CloseReason;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\Asset;
use App\Models\IssueType;
use App\Models\LibrenmsConnection;
use App\Models\MonitorAlert;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Turns LibreNMS alerts into tickets, without flooding the queue. */
class AlertTicketService
{
    /** Devices failing within this many minutes of each other count as one incident. */
    private const MASS_MINUTES = 5;

    /** A new critical alert for the same company within this many minutes joins the active LibreNMS ticket. */
    private const RELATED_MINUTES = 15;

    /** An alert can slip between two state queries, so one missed fetch is not yet a recovery. */
    private const MISSED_SECONDS = 90;

    /** How LibreNMS marks an alert someone has seen. */
    private const ACKNOWLEDGED = 2;

    private const MOST_LISTED = 100;

    public function __construct(private TicketService $tickets) {}

    /**
     * @param  array<int, array<string, mixed>>  $alerts  the complete list of open alerts, keyed by ID
     * @param  array<int, array{name: ?string, severity: ?string}>  $rules
     */
    public function process(LibrenmsConnection $connection, array $alerts, array $rules = []): void
    {
        DB::transaction(function () use ($connection, $alerts, $rules): void {
            $this->recordOpen($connection, $alerts, $rules);
            $this->recordCleared($connection, array_keys($alerts));
            $this->openTickets($connection);
            $this->resolveRecovered($connection);
        });
    }

    public function createFromAlert(MonitorAlert $alert, User $actor): Ticket
    {
        return DB::transaction(function () use ($alert, $actor): Ticket {
            $alert = MonitorAlert::lockForUpdate()->findOrFail($alert->id);

            return $alert->ticket ?? $this->createTicket(collect([$alert]), $actor);
        });
    }

    /**
     * One ticket for each company. Anything already on a ticket is left there.
     *
     * @param  Collection<int, MonitorAlert>  $alerts
     * @param  array{subject?: ?string, severity?: mixed}  $data
     * @return Collection<int, Ticket>
     */
    public function createFromAlerts(Collection $alerts, User $actor, array $data = []): Collection
    {
        return DB::transaction(fn () => $this->free($alerts)->get()->groupBy('telco_id')->toBase()->map(function (Collection $group) use ($actor, $data): Ticket {
            $devices = $group->unique('device_id')->count();

            return $this->createTicket($group, $actor, array_filter([
                'subject' => ($data['subject'] ?? null) ?: ($devices > 1 ? "{$group->count()} LibreNMS alerts on {$devices} devices" : null),
                'severity' => $data['severity'] ?? null,
                // They decided what belongs together, so nothing else joins by itself.
            ]) + ['answers' => null]);
        })->values());
    }

    /**
     * Anything from another company, or already on a ticket, is left where it is.
     *
     * @param  Collection<int, MonitorAlert>  $alerts
     * @return int how many were added
     */
    public function addToTicket(Collection $alerts, Ticket $ticket): int
    {
        return DB::transaction(function () use ($alerts, $ticket): int {
            $added = $this->free($alerts)->where('telco_id', $ticket->telco_id)->get();

            if ($added->isNotEmpty()) {
                $added->each->update(['ticket_id' => $ticket->id]);
                $this->post($ticket, "LibreNMS: added to this ticket\n".$this->describe($added));
            }

            return $added->count();
        });
    }

    /** Hidden until it recovers and happens again. Nothing changes in LibreNMS. @param Collection<int, MonitorAlert> $alerts */
    public function dismiss(Collection $alerts, User $actor): void
    {
        MonitorAlert::whereKey($alerts->modelKeys())->whereNull('dismissed_at')->update(['dismissed_at' => now(), 'dismissed_by_id' => $actor->id]);
    }

    /** @param Collection<int, MonitorAlert> $alerts */
    public function bringBack(Collection $alerts): void
    {
        MonitorAlert::whereKey($alerts->modelKeys())->update(['dismissed_at' => null, 'dismissed_by_id' => null]);
    }

    private function free(Collection $alerts): Builder
    {
        return MonitorAlert::with('asset')->whereKey($alerts->modelKeys())->whereNull('ticket_id')->orderBy('raised_at')->orderBy('id')->lockForUpdate();
    }

    private function recordOpen(LibrenmsConnection $connection, array $alerts, array $rules): void
    {
        $assets = $connection->assets()->pluck('id', 'librenms_device_id');

        foreach ($alerts as $id => $alert) {
            $rule = $rules[(int) $alert['rule_id']] ?? null;
            $row = MonitorAlert::firstOrNew(['open_key' => "{$connection->id}:{$id}"], ['raised_at' => now()]);
            $row->fill([
                'telco_id' => $connection->telco_id,
                'librenms_connection_id' => $connection->id,
                'asset_id' => $assets[(int) $alert['device_id']] ?? null,
                'external_id' => $id,
                'device_id' => (int) $alert['device_id'],
                'rule_id' => (int) $alert['rule_id'],
                'rule_name' => mb_substr((string) ($rule['name'] ?? $alert['name'] ?? $alert['rule'] ?? "Rule {$alert['rule_id']}"), 0, 255),
                'fault' => Fault::describe($alert),
                'is_acknowledged' => (int) ($alert['state'] ?? 1) === self::ACKNOWLEDGED,
                'severity' => $alert['severity'] ?? $rule['severity'] ?? $row->severity ?? 'warning',
                'last_seen_at' => now(),
            ])->save();
        }
    }

    private function recordCleared(LibrenmsConnection $connection, array $openIds): void
    {
        $cleared = $connection->alerts()
            ->whereNotNull('open_key')
            ->whereNotIn('external_id', $openIds)
            ->where('last_seen_at', '<=', now()->subSeconds(self::MISSED_SECONDS))
            ->with(['asset', 'ticket'])
            ->get();

        $cleared->each->update(['open_key' => null, 'cleared_at' => now()]);

        foreach ($cleared->whereNotNull('ticket_id')->groupBy('ticket_id') as $group) {
            $this->post($group->first()->ticket, "LibreNMS: recovered\n".$this->describe($group));
        }
    }

    private function openTickets(LibrenmsConnection $connection): void
    {
        $waiting = $connection->alerts()
            ->unhandled()->whereNull('ticket_id')->where('severity', 'critical')
            ->with('asset')->orderBy('raised_at')->orderBy('id')->get()
            ->filter(fn (MonitorAlert $a) => $a->asset?->isInScope());

        $ready = fn () => $waiting
            ->where('ticket_id', null)
            ->filter(fn (MonitorAlert $a) => $a->raised_at->lte(now()->subMinutes($connection->hold_minutes)))
            ->sortBy(fn (MonitorAlert $a) => count($this->ancestors($a->asset)));

        foreach ($ready() as $alert) {
            if ($ticket = $this->existingTicket($alert)) {
                $this->join($alert, $ticket);
            }
        }

        $this->openCombined($connection, $waiting->where('ticket_id', null), $ready()->first());

        foreach ($ready() as $alert) {
            // Checked again: a ticket opened a moment ago may be for this device, its parent, or the same company.
            if ($ticket = $this->existingTicket($alert)) {
                $this->join($alert, $ticket);
            } else {
                $this->createTicket(collect([$alert]));
            }
        }
    }

    private function openCombined(LibrenmsConnection $connection, Collection $waiting, ?MonitorAlert $first): void
    {
        if (! $first) {
            return;
        }

        $start = $waiting->min('raised_at');
        $together = $waiting->filter(fn (MonitorAlert $a) => $a->raised_at->lte($start->copy()->addMinutes(self::MASS_MINUTES)));
        $devices = $together->unique('device_id')->count();

        if ($devices < 2) {
            return;
        }

        $isMass = $devices >= max(2, $connection->mass_outage_devices);
        $this->createTicket($together->values(), with: $isMass ? [] : [
            'severity' => $first->severity === 'critical' ? Severity::S2 : Severity::S3,
            'subject' => mb_substr(($first->asset?->name ?? "Device {$first->device_id}").": {$first->rule_name} (+".($devices - 1).' more)', 0, 255),
            'answers' => null,
        ]);
    }

    private function existingTicket(MonitorAlert $alert): ?Ticket
    {
        // Flapping: the same alert already had a ticket that is open or only just resolved.
        $previous = MonitorAlert::query()
            ->where($alert->only(['librenms_connection_id', 'device_id', 'rule_id']))
            ->whereNotNull('ticket_id')->latest('id')->first()?->ticket;

        if ($previous && ($previous->status->isActive() || $previous->resolved_at?->gte(now()->subDay()))) {
            return $previous;
        }

        $active = fn (): Builder => Ticket::query()->active()->where('telco_id', $alert->telco_id)->where('source', TicketSource::LibreNms);

        // The same device, or a parent device that is down, already has a ticket.
        $family = [$alert->asset_id, ...$this->ancestors($alert->asset)];
        $ticket = $active()
            ->whereHas('alerts', fn (Builder $q) => $q->whereNotNull('open_key')->whereIn('asset_id', $family))
            ->oldest('id')->first();

        // A mass outage still unfolding.
        $ticket ??= $active()->where('answers->mass_outage', true)
            ->where('created_at', '>=', now()->subMinutes(30))
            ->whereHas('alerts', fn (Builder $q) => $q->whereNotNull('open_key'))
            ->latest('id')->first();

        // Another device on the same company went down around the same time: combine into one ticket.
        return $ticket ?? $active()
            ->where('created_at', '>=', now()->subMinutes(self::RELATED_MINUTES))
            ->whereHas('alerts', fn (Builder $q) => $q->whereNotNull('open_key'))
            ->oldest('id')->first();
    }

    private function join(MonitorAlert $alert, Ticket $ticket): void
    {
        $alert->update(['ticket_id' => $ticket->id]);

        // Staff already decided this one isn't ours; keep it linked but closed.
        if ($ticket->close_reason === CloseReason::OutOfScope) {
            return;
        }

        // Skip posting a duplicate message when another "Device Down" rule (e.g. ICMP + SNMP) is already open for this device.
        $duplicateDown = $this->isDeviceDown($alert) && $ticket->alerts()
            ->whereKeyNot($alert->id)
            ->where('device_id', $alert->device_id)
            ->whereNotNull('open_key')
            ->get()
            ->contains(fn (MonitorAlert $other) => $this->isDeviceDown($other));

        if (! $duplicateDown) {
            $this->post($ticket, "LibreNMS: new alert\n".$this->describe(collect([$alert])));
        }

        if (! $ticket->status->isActive()) {
            $this->tickets->changeStatus($ticket, TicketStatus::Open, null);
        }
    }

    /**
     * @param  Collection<int, MonitorAlert>  $alerts
     * @param  array<string, mixed>  $with  used instead of what we'd have written
     */
    private function createTicket(Collection $alerts, ?User $actor = null, array $with = []): Ticket
    {
        $first = $alerts->first();
        $devices = $alerts->unique('device_id')->count();
        $mass = $devices > 1;
        $device = $first->asset?->name ?? "Device {$first->device_id}";

        $ticket = $this->tickets->create([
            'telco_id' => $first->telco_id,
            'issue_type_id' => $this->issueTypeFor($first->asset, $mass)?->id,
            'asset_id' => $mass ? null : $first->asset_id,
            'site_id' => $mass ? null : $first->asset?->site_id,
            'severity' => match (true) {
                $mass => Severity::S1,
                $first->severity === 'critical' => Severity::S2,
                default => Severity::S3,
            },
            'subject' => mb_substr($mass ? "Possible outage: {$devices} devices down" : "{$device}: {$first->rule_name}", 0, 255),
            'description' => "LibreNMS raised:\n".$this->describe($alerts),
            'answers' => $mass ? ['mass_outage' => true] : null,
            ...$with,
        ], TicketSource::LibreNms, $actor);

        $alerts->each->update(['ticket_id' => $ticket->id]);

        return $ticket;
    }

    private function resolveRecovered(LibrenmsConnection $connection): void
    {
        Ticket::query()->active()
            ->where('telco_id', $connection->telco_id)
            ->where('source', TicketSource::LibreNms)
            ->whereHas('alerts')
            ->whereDoesntHave('alerts', fn (Builder $q) => $q
                ->whereNotNull('open_key')
                ->orWhere('cleared_at', '>', now()->subMinutes($connection->recovery_minutes)))
            // Once a person has touched it, a person decides when it is done.
            ->whereDoesntHave('messages', fn (Builder $q) => $q->whereNotNull('user_id'))
            ->whereDoesntHave('events', fn (Builder $q) => $q->whereNotNull('user_id'))
            ->get()
            ->each(fn (Ticket $t) => $this->tickets->changeStatus($t, TicketStatus::Resolved, null, CloseReason::Recovered));
    }

    private function post(Ticket $ticket, string $body): void
    {
        $this->tickets->reply($ticket, null, $body, false, TicketSource::LibreNms);
    }

    /** @param  Collection<int, MonitorAlert>  $alerts */
    private function describe(Collection $alerts): string
    {
        $seenDown = [];
        $collapsed = $alerts->filter(function (MonitorAlert $a) use (&$seenDown): bool {
            if (! $this->isDeviceDown($a)) {
                return true;
            }

            if (isset($seenDown[$a->device_id])) {
                return false;
            }

            return $seenDown[$a->device_id] = true;
        })->values();

        $more = $collapsed->count() - self::MOST_LISTED;

        return $collapsed->take(self::MOST_LISTED)->map(fn (MonitorAlert $a) => '• '.($a->asset?->traceName() ?? "Device {$a->device_id}").": {$a->rule_name}".($a->fault ? " ({$a->fault})" : ''))->implode("\n").($more > 0 ? "\n…and {$more} more" : '');
    }

    private function isDeviceDown(MonitorAlert $alert): bool
    {
        return stripos((string) $alert->rule_name, 'device down') !== false;
    }

    private function issueTypeFor(?Asset $asset, bool $mass): ?IssueType
    {
        $mikrotik = in_array($asset?->os, ['routeros', 'swos'], true);

        return IssueType::where('is_active', true)->where('in_scope', true)
            ->where('slug', $mass || $mikrotik ? 'mikrotik' : 'vm-server')->first();
    }

    /** @return list<int> nearest first */
    private function ancestors(?Asset $asset): array
    {
        $ids = [];

        while ($asset?->parent_id && ! in_array($asset->parent_id, $ids, true) && count($ids) < 20) {
            $ids[] = $asset->parent_id;
            $asset = $asset->parent;
        }

        return $ids;
    }
}
