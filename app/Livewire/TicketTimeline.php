<?php

namespace App\Livewire;

use App\Enums\ChangeStatus;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\AssetResource;
use App\Filament\Admin\Resources\TicketResource;
use App\Models\MonitorAlert;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Services\Pager\Pager;
use App\Services\Reports\MonthlyReports;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** Vertical lifecycle timeline for one ticket: LibreNMS alerts, recoveries, status changes, paging and approvals. Staff only. */
class TicketTimeline extends Component
{
    #[Locked]
    public int $ticketId;

    public function mount(Ticket $record): void
    {
        $this->ticketId = $record->id;
    }

    #[On('ticket-updated')]
    #[On('ticket-changed')]
    public function refreshTimeline(): void {}

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);

        $ticket = Ticket::query()
            ->with(['requester', 'createdBy', 'alerts.asset', 'alerts.connection', 'events.user', 'changeRequests'])
            ->findOrFail($this->ticketId);

        Gate::authorize('view', $ticket);

        $tz = config('app.display_timezone');
        $entries = $this->buildEntries($ticket, $tz);
        $related = $this->findRelated($ticket);

        return view('livewire.ticket-timeline', [
            'entries' => $entries,
            'openAlerts' => $ticket->alerts->whereNull('cleared_at')->count(),
            'recoveredAlerts' => $ticket->alerts->whereNotNull('cleared_at')->count(),
            'relatedTickets' => $related['tickets'],
            'relatedAlerts' => $related['alerts'],
        ]);
    }

    /**
     * Other tickets and unattached alerts for the same company around the same time or on related devices.
     *
     * @return array{tickets: list<array<string, mixed>>, alerts: list<array<string, mixed>>}
     */
    private function findRelated(Ticket $ticket): array
    {
        $earliestAlert = $ticket->alerts->min('raised_at');
        $anchor = $earliestAlert && $earliestAlert->lt($ticket->created_at) ? $earliestAlert : $ticket->created_at;
        $from = $anchor->copy()->subMinutes(30);
        $until = $anchor->copy()->addMinutes(30);

        $relatedTickets = Ticket::query()
            ->where('telco_id', $ticket->telco_id)
            ->whereKeyNot($ticket->id)
            ->whereNull('merged_into_id')
            ->where(function (Builder $q) use ($ticket, $from, $until): void {
                $q->whereBetween('created_at', [$from, $until]);

                if ($ticket->outage_id) {
                    $q->orWhere('outage_id', $ticket->outage_id);
                }

                if ($ticket->site_id) {
                    $q->orWhere(fn (Builder $s) => $s->active()->where('site_id', $ticket->site_id));
                }
            })
            ->with('asset')
            ->limit(12)
            ->get()
            ->sortBy(fn (Ticket $t) => abs($anchor->diffInSeconds($t->created_at)))
            ->take(8)
            ->values();

        $ticketIds = $relatedTickets->pluck('id')->push($ticket->id)->all();

        // Other down alerts around the same time not already shown via this ticket or the related tickets above.
        $otherAlerts = MonitorAlert::query()
            ->where('telco_id', $ticket->telco_id)
            ->where(fn (Builder $q) => $q->whereNull('ticket_id')->orWhereNotIn('ticket_id', $ticketIds))
            ->whereBetween('raised_at', [$from, $until])
            ->with('asset')
            ->orderBy('raised_at')
            ->limit(30)
            ->get()
            ->groupBy(fn (MonitorAlert $a) => "{$a->device_id}:{$a->rule_name}")
            ->take(6)
            ->map(function (Collection $group) use ($anchor): array {
                /** @var MonitorAlert $first */
                $first = $group->first();
                $open = $group->whereNull('cleared_at')->count();

                return [
                    'device' => $first->asset?->name ?? "Device {$first->device_id}",
                    'rule' => $first->rule_name ?: 'Alert',
                    'count' => $group->count(),
                    'open' => $open > 0,
                    'when' => $this->relativeTo($anchor, $first->raised_at),
                    'url' => $first->asset ? AssetResource::getUrl('view', ['record' => $first->asset]) : null,
                ];
            })
            ->values()
            ->all();

        return [
            'tickets' => $relatedTickets->map(fn (Ticket $t): array => [
                'number' => $t->number,
                'subject' => $t->subject,
                'status' => $t->status->getLabel(),
                'resolved' => ! $t->status->isActive(),
                'when' => $this->relativeTo($anchor, $t->created_at),
                'url' => TicketResource::getUrl('view', ['record' => $t]),
            ])->all(),
            'alerts' => $otherAlerts,
        ];
    }

    private function relativeTo(CarbonInterface $anchor, CarbonInterface $at): string
    {
        $seconds = (int) $anchor->diffInSeconds($at, false);

        if (abs($seconds) < 60) {
            return 'same time';
        }

        $span = $this->duration($anchor, $at);

        return $seconds < 0 ? "{$span} earlier" : "{$span} later";
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildEntries(Ticket $ticket, string $tz): array
    {
        $raw = [];
        $now = now();

        // Group LibreNMS alert raises that happened in the same minute.
        foreach ($this->groupAlerts($ticket->alerts, 'raised_at') as $idx => $group) {
            /** @var MonitorAlert $first */
            $first = $group->first();
            $critical = $group->contains(fn (MonitorAlert $a) => $a->severity === 'critical');
            $openCount = $group->whereNull('cleared_at')->count();
            $rules = $group->pluck('rule_name')->filter()->unique()->values();
            $title = $group->count() === 1
                ? ($first->rule_name ?: 'LibreNMS alert')
                : $group->count().' alerts raised'.($rules->count() === 1 ? " · {$rules->first()}" : '');

            $raw[] = [
                'id' => "alert-raise-{$idx}-{$first->id}",
                'category' => 'alert',
                'tone' => $critical ? 'danger' : 'warning',
                'badge' => $group->count() > 1 ? "{$group->count()} Alerts" : 'Alert',
                'at' => $first->raised_at,
                'title' => $title,
                'subtitle' => $group->count() === 1
                    ? trim(($first->asset?->name ?? "Device {$first->device_id}").($first->fault ? " · {$first->fault}" : ''))
                    : ($openCount > 0 ? "{$openCount} still open" : 'All recovered'),
                'ongoing' => $openCount > 0,
                'items' => $group->map(fn (MonitorAlert $a): array => [
                    'label' => ($a->asset?->name ?? "Device {$a->device_id}").": {$a->rule_name}",
                    'detail' => $a->fault,
                    'meta' => $a->cleared_at ? 'Lasted '.$this->duration($a->raised_at, $a->cleared_at) : 'Still open · '.$this->duration($a->raised_at, $now),
                    'recovered' => $a->cleared_at !== null,
                    'url' => $a->librenmsUrl('alerts'),
                ])->values()->all(),
            ];
        }

        // Group LibreNMS alert recoveries that happened in the same minute.
        foreach ($this->groupAlerts($ticket->alerts->whereNotNull('cleared_at'), 'cleared_at') as $idx => $group) {
            /** @var MonitorAlert $first */
            $first = $group->first();
            $rules = $group->pluck('rule_name')->filter()->unique()->values();
            $title = $group->count() === 1
                ? 'Recovered: '.($first->rule_name ?: 'LibreNMS alert')
                : $group->count().' alerts recovered'.($rules->count() === 1 ? " · {$rules->first()}" : '');

            $raw[] = [
                'id' => "alert-clear-{$idx}-{$first->id}",
                'category' => 'alert',
                'tone' => 'success',
                'badge' => $group->count() > 1 ? "{$group->count()} Recovered" : 'Recovered',
                'at' => $first->cleared_at,
                'title' => $title,
                'subtitle' => $group->count() === 1
                    ? trim(($first->asset?->name ?? "Device {$first->device_id}").' · after '.$this->duration($first->raised_at, $first->cleared_at))
                    : 'Cleared in LibreNMS',
                'ongoing' => false,
                'items' => $group->map(fn (MonitorAlert $a): array => [
                    'label' => ($a->asset?->name ?? "Device {$a->device_id}").": {$a->rule_name}",
                    'detail' => $a->fault,
                    'meta' => 'After '.$this->duration($a->raised_at, $a->cleared_at),
                    'recovered' => true,
                    'url' => $a->librenmsUrl('alerts'),
                ])->values()->all(),
            ];
        }

        // Ticket creation milestone.
        $openedBy = $ticket->requester?->name ?? $ticket->contact_name ?? $ticket->createdBy?->name;
        $raw[] = [
            'id' => "ticket-opened-{$ticket->id}",
            'category' => 'update',
            'tone' => 'info',
            'badge' => 'Opened',
            'at' => $ticket->created_at,
            'title' => 'Ticket opened via '.$ticket->source->getLabel(),
            'subtitle' => $openedBy ? "By {$openedBy}" : strtoupper($ticket->severity->value).' · '.$ticket->severity->getLabel(),
            'ongoing' => false,
            'items' => [],
        ];

        // Ticket lifecycle events.
        foreach ($ticket->events->where('type', '!=', 'created') as $event) {
            $described = $this->describeEvent($event, $ticket);
            $raw[] = [
                'id' => "event-{$event->id}",
                'category' => 'update',
                'tone' => $described['tone'],
                'badge' => $described['badge'],
                'at' => $event->created_at,
                'title' => $described['title'],
                'subtitle' => $described['subtitle'],
                'ongoing' => false,
                'items' => [],
            ];
        }

        // Change requests.
        foreach ($ticket->changeRequests as $change) {
            $approved = $change->status === ChangeStatus::Approved;
            $raw[] = [
                'id' => "change-{$change->id}",
                'category' => 'update',
                'tone' => $approved ? 'success' : 'purple',
                'badge' => 'Change',
                'at' => $change->decided_at ?? $change->starts_at ?? $change->created_at,
                'title' => $change->title,
                'subtitle' => ucfirst((string) $change->risk).' risk · '.$change->status->getLabel().($change->decided_by_name ? " by {$change->decided_by_name}" : ''),
                'ongoing' => false,
                'items' => [],
            ];
        }

        usort($raw, fn (array $a, array $b): int => $a['at']->getTimestampMs() <=> $b['at']->getTimestampMs());

        $entries = [];
        $previousAt = null;

        foreach ($raw as $entry) {
            /** @var CarbonInterface $at */
            $at = $entry['at'];
            $display = $at->copy()->timezone($tz);
            $gap = $previousAt && $previousAt->diffInSeconds($at) >= 60
                ? '+'.$this->duration($previousAt, $at)
                : null;

            $entries[] = [
                ...$entry,
                'atMs' => $at->getTimestampMs(),
                'time' => $display->format('M j, g:i A'),
                'exact' => $display->format('M j, Y, g:i:s A'),
                'gap' => $gap,
            ];
            unset($entries[array_key_last($entries)]['at']);
            $previousAt = $at;
        }

        return $entries;
    }

    /**
     * Groups alerts whose timestamp falls within 60 seconds of each other.
     *
     * @param  Collection<int, MonitorAlert>  $alerts
     * @return list<Collection<int, MonitorAlert>>
     */
    private function groupAlerts(Collection $alerts, string $column): array
    {
        $sorted = $alerts->sortBy(fn (MonitorAlert $a) => $a->{$column}?->getTimestampMs() ?? 0)->values();
        $groups = [];

        foreach ($sorted as $alert) {
            $at = $alert->{$column};

            if (! $at) {
                continue;
            }

            $lastIndex = count($groups) - 1;

            if ($lastIndex >= 0 && $groups[$lastIndex]->first()->{$column}->diffInSeconds($at) <= 60) {
                $groups[$lastIndex]->push($alert);
            } else {
                $groups[] = collect([$alert]);
            }
        }

        return $groups;
    }

    /** @return array{tone: string, badge: string, title: string, subtitle: ?string} */
    private function describeEvent(TicketEvent $event, Ticket $ticket): array
    {
        $who = $event->user?->name ?? 'System';
        $data = $event->data ?? [];

        return match ($event->type) {
            'status_changed' => (function () use ($who, $data, $ticket): array {
                $to = TicketStatus::tryFrom((string) ($data['to'] ?? ''));
                $resolved = $to && ! $to->isActive();

                return [
                    'tone' => $resolved ? 'success' : 'info',
                    'badge' => $resolved ? 'Resolved' : 'Status',
                    'title' => "{$who} set status to ".($to?->getLabel() ?? 'unknown'),
                    'subtitle' => $resolved && $ticket->close_reason ? $ticket->close_reason->getLabel() : null,
                ];
            })(),
            'assigned' => [
                'tone' => 'neutral',
                'badge' => 'Assigned',
                'title' => empty($data['to'])
                    ? "{$who} unassigned this ticket"
                    : (empty($data['auto']) ? "{$who} assigned to {$data['to']}" : "Auto-assigned to {$data['to']}"),
                'subtitle' => null,
            ],
            'rang' => [
                'tone' => 'warning',
                'badge' => 'Pager',
                'title' => 'Rang '.($data['who'] ?? 'someone').'\'s phone',
                'subtitle' => null,
            ],
            'paged' => [
                'tone' => 'warning',
                'badge' => 'Pager',
                'title' => 'Sent '.($data['who'] ?? 'someone').' a '.(Pager::CHANNELS[$data['how'] ?? ''] ?? 'message'),
                'subtitle' => null,
            ],
            'acknowledged' => [
                'tone' => 'success',
                'badge' => 'Ack',
                'title' => "{$who} is on it",
                'subtitle' => null,
            ],
            'merged' => [
                'tone' => 'purple',
                'badge' => 'Merged',
                'title' => "{$who} merged ".($data['from'] ?? 'another ticket').' here',
                'subtitle' => null,
            ],
            'rated' => [
                'tone' => 'success',
                'badge' => 'Rated',
                'title' => "{$who} rated ".($data['stars'] ?? '?').' / 5',
                'subtitle' => null,
            ],
            'details_changed' => [
                'tone' => 'neutral',
                'badge' => 'Updated',
                'title' => "{$who} updated ticket details",
                'subtitle' => null,
            ],
            default => [
                'tone' => 'neutral',
                'badge' => 'Event',
                'title' => "{$who}: ".str($event->type)->headline(),
                'subtitle' => null,
            ],
        };
    }

    private function duration(?CarbonInterface $start, ?CarbonInterface $end): string
    {
        if (! $start || ! $end) {
            return '';
        }

        $minutes = (int) $start->diffInMinutes($end);

        if ($minutes < 1) {
            return max(1, (int) $start->diffInSeconds($end)).'s';
        }

        return MonthlyReports::duration($minutes);
    }
}
