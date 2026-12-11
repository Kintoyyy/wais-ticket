<?php

namespace App\Livewire;

use App\Enums\ChangeStatus;
use App\Enums\OutageStatus;
use App\Filament\Admin\Resources\AssetResource;
use App\Filament\Admin\Resources\OutageResource;
use App\Filament\Admin\Resources\TicketResource;
use App\Models\ChangeRequest;
use App\Models\MaintenanceWindow;
use App\Models\MonitorAlert;
use App\Models\Outage;
use App\Models\Telco;
use App\Models\Ticket;
use App\Services\Reports\MonthlyReports;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Horizontal activity timeline of a company's LibreNMS alerts, recoveries, tickets, outages and maintenance. Staff only. */
class CompanyTimeline extends Component
{
    /** @var array<string, array{label: string, hours: int}> */
    public const RANGES = [
        '24h' => ['label' => '24 hours', 'hours' => 24],
        '3d' => ['label' => '3 days', 'hours' => 72],
        '7d' => ['label' => '7 days', 'hours' => 168],
        '30d' => ['label' => '30 days', 'hours' => 720],
    ];

    private const MAX_ALERTS = 400;

    private const MAX_TICKETS = 200;

    #[Locked]
    public int $telcoId;

    public string $range = '7d';

    /** Number of windows shifted backwards from now (0 = ends at now). */
    public int $shift = 0;

    public function mount(Telco $record): void
    {
        $this->telcoId = $record->id;
    }

    public function setRange(string $range): void
    {
        if (isset(self::RANGES[$range])) {
            $this->range = $range;
            $this->shift = 0;
        }
    }

    public function pan(int $delta): void
    {
        $this->shift = max(0, $this->shift + $delta);
    }

    public function resetWindow(): void
    {
        $this->shift = 0;
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);

        $telco = Telco::findOrFail($this->telcoId);
        $hours = self::RANGES[$this->range]['hours'] ?? 168;
        $tz = config('app.display_timezone');
        $now = now();
        $end = $this->shift > 0 ? $now->copy()->subHours($hours * $this->shift) : $now->copy();
        $start = $end->copy()->subHours($hours);

        $events = $this->collectEvents($telco, $start, $end, $now);

        $startDisplay = $start->copy()->timezone($tz);
        $endDisplay = $end->copy()->timezone($tz);
        $windowLabel = $startDisplay->isSameDay($endDisplay)
            ? $startDisplay->format('M j, Y, g:i A').' – '.$endDisplay->format('g:i A')
            : $startDisplay->format('M j, g:i A').' – '.$endDisplay->format('M j, Y, g:i A');

        return view('livewire.company-timeline', [
            'ranges' => self::RANGES,
            'window' => [
                'startMs' => $start->getTimestampMs(),
                'endMs' => $end->getTimestampMs(),
                'nowMs' => $now->getTimestampMs(),
                'tz' => $tz,
                'label' => $windowLabel,
                'shift' => $this->shift,
            ],
            'events' => $events,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectEvents(Telco $telco, Carbon $start, Carbon $end, Carbon $now): array
    {
        $items = [];

        $alerts = MonitorAlert::query()
            ->where('telco_id', $telco->id)
            ->where('raised_at', '<=', $end)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $open) => $open->whereNull('cleared_at')->whereNull('dismissed_at'))
                ->orWhere('cleared_at', '>=', $start)
                ->orWhere('dismissed_at', '>=', $start))
            ->with(['asset', 'ticket', 'connection'])
            ->orderByDesc('raised_at')
            ->limit(self::MAX_ALERTS)
            ->get()
            ->reverse()
            ->values();

        foreach ($alerts as $alert) {
            $deviceName = $alert->asset?->name ?? "Device {$alert->device_id}";
            $deviceUrl = $alert->asset ? AssetResource::getUrl('view', ['record' => $alert->asset]) : null;
            $ticketUrl = $alert->ticket_id ? TicketResource::getUrl('view', ['record' => $alert->ticket_id]) : null;
            $librenmsUrl = $alert->librenmsUrl('alerts');
            $isCritical = $alert->severity === 'critical';
            $stoppedAt = $alert->cleared_at && $alert->dismissed_at
                ? ($alert->cleared_at->lt($alert->dismissed_at) ? $alert->cleared_at : $alert->dismissed_at)
                : ($alert->cleared_at ?? $alert->dismissed_at);
            $duration = match (true) {
                $alert->cleared_at !== null => 'Lasted '.$this->duration($alert->raised_at, $alert->cleared_at),
                $alert->dismissed_at !== null => 'Dismissed after '.$this->duration($alert->raised_at, $alert->dismissed_at),
                default => 'Still open · '.$this->duration($alert->raised_at, $now),
            };

            $items[] = [
                'id' => "alert-{$alert->id}",
                'kind' => 'alert',
                'lane' => 'alerts',
                'severity' => $isCritical ? 'critical' : 'warning',
                'startMs' => $alert->raised_at->getTimestampMs(),
                'endMs' => $stoppedAt?->getTimestampMs(),
                'ongoing' => $stoppedAt === null,
                'title' => $alert->rule_name ?: 'LibreNMS alert',
                'device' => $deviceName,
                'detail' => $alert->fault,
                'meta' => trim(ucfirst((string) $alert->severity)." · {$duration}"),
                'ticketNumber' => $alert->ticket?->number,
                'ticketUrl' => $ticketUrl,
                'url' => $ticketUrl ?? $deviceUrl,
                'deviceUrl' => $deviceUrl,
                'librenmsUrl' => $librenmsUrl,
            ];

            if ($alert->cleared_at && $alert->cleared_at->betweenIncluded($start, $end)) {
                $items[] = [
                    'id' => "recovered-{$alert->id}",
                    'kind' => 'recovered',
                    'lane' => 'alerts',
                    'severity' => 'recovered',
                    'startMs' => $alert->cleared_at->getTimestampMs(),
                    'endMs' => null,
                    'ongoing' => false,
                    'title' => 'Recovered: '.($alert->rule_name ?: 'LibreNMS alert'),
                    'device' => $deviceName,
                    'detail' => $alert->fault,
                    'meta' => 'Recovered after '.$this->duration($alert->raised_at, $alert->cleared_at),
                    'ticketNumber' => $alert->ticket?->number,
                    'ticketUrl' => $ticketUrl,
                    'url' => $ticketUrl ?? $deviceUrl,
                    'deviceUrl' => $deviceUrl,
                    'librenmsUrl' => $librenmsUrl,
                ];
            }
        }

        $tickets = Ticket::query()
            ->where('telco_id', $telco->id)
            ->whereNull('merged_into_id')
            ->where('created_at', '<=', $end)
            ->where(fn (Builder $q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>=', $start))
            ->with(['asset', 'assignee', 'issueType'])
            ->orderByDesc('created_at')
            ->limit(self::MAX_TICKETS)
            ->get()
            ->reverse()
            ->values();

        foreach ($tickets as $ticket) {
            $ticketUrl = TicketResource::getUrl('view', ['record' => $ticket]);
            $deviceUrl = $ticket->asset ? AssetResource::getUrl('view', ['record' => $ticket->asset]) : null;
            $active = $ticket->status->isActive();
            $facts = array_filter([
                strtoupper($ticket->severity->value),
                'via '.$ticket->source->getLabel(),
                $ticket->assignee?->name,
                $active
                    ? 'Open · '.$ticket->status->getLabel()
                    : trim(($ticket->close_reason?->getLabel() ?? 'Resolved').' after '.$this->duration($ticket->created_at, $ticket->resolved_at)),
            ]);

            $items[] = [
                'id' => "ticket-{$ticket->id}",
                'kind' => 'ticket',
                'lane' => 'tickets',
                'severity' => $ticket->severity->value,
                'startMs' => $ticket->created_at->getTimestampMs(),
                'endMs' => $ticket->resolved_at?->getTimestampMs(),
                'ongoing' => $active,
                'title' => "{$ticket->number} · {$ticket->subject}",
                'device' => $ticket->asset?->name,
                'detail' => $ticket->issueType?->name,
                'meta' => implode(' · ', $facts),
                'ticketNumber' => $ticket->number,
                'ticketUrl' => $ticketUrl,
                'url' => $ticketUrl,
                'deviceUrl' => $deviceUrl,
                'librenmsUrl' => null,
            ];

            if ($ticket->resolved_at && $ticket->resolved_at->betweenIncluded($start, $end)) {
                $items[] = [
                    'id' => "resolved-{$ticket->id}",
                    'kind' => 'resolved',
                    'lane' => 'tickets',
                    'severity' => 'recovered',
                    'startMs' => $ticket->resolved_at->getTimestampMs(),
                    'endMs' => null,
                    'ongoing' => false,
                    'title' => "Resolved: {$ticket->number} · {$ticket->subject}",
                    'device' => $ticket->asset?->name,
                    'detail' => $ticket->resolution,
                    'meta' => trim(($ticket->close_reason?->getLabel() ?? 'Resolved').' after '.$this->duration($ticket->created_at, $ticket->resolved_at)),
                    'ticketNumber' => $ticket->number,
                    'ticketUrl' => $ticketUrl,
                    'url' => $ticketUrl,
                    'deviceUrl' => $deviceUrl,
                    'librenmsUrl' => null,
                ];
            }
        }

        $outages = Outage::query()
            ->whereHas('tickets', fn (Builder $q) => $q->where('telco_id', $telco->id))
            ->where('created_at', '<=', $end)
            ->where(fn (Builder $q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>=', $start))
            ->orderBy('created_at')
            ->get();

        foreach ($outages as $outage) {
            $ongoing = $outage->status !== OutageStatus::Resolved;
            $items[] = [
                'id' => "outage-{$outage->id}",
                'kind' => 'outage',
                'lane' => 'ops',
                'severity' => 'critical',
                'startMs' => $outage->created_at->getTimestampMs(),
                'endMs' => $outage->resolved_at?->getTimestampMs(),
                'ongoing' => $ongoing,
                'title' => $outage->title,
                'device' => null,
                'detail' => $outage->root_cause,
                'meta' => $ongoing
                    ? 'Outage · '.$outage->status->getLabel()
                    : 'Outage resolved after '.$this->duration($outage->created_at, $outage->resolved_at),
                'ticketNumber' => null,
                'ticketUrl' => null,
                'url' => OutageResource::getUrl('view', ['record' => $outage]),
                'deviceUrl' => null,
                'librenmsUrl' => null,
            ];
        }

        $changes = ChangeRequest::query()
            ->where('status', ChangeStatus::Approved)
            ->whereHas('ticket', fn (Builder $q) => $q->where('telco_id', $telco->id))
            ->whereRaw('coalesce(starts_at, decided_at) <= ?', [$end])
            ->where(fn (Builder $q) => $q->where('ends_at', '>=', $start)->orWhereRaw('coalesce(starts_at, decided_at) >= ?', [$start]))
            ->with('ticket.asset')
            ->orderByRaw('coalesce(starts_at, decided_at)')
            ->get();

        foreach ($changes as $change) {
            $at = $change->starts_at ?? $change->decided_at ?? $change->created_at;
            $ticketUrl = $change->ticket_id ? TicketResource::getUrl('view', ['record' => $change->ticket_id]) : null;
            $items[] = [
                'id' => "change-{$change->id}",
                'kind' => 'change',
                'lane' => 'ops',
                'severity' => 'info',
                'startMs' => $at->getTimestampMs(),
                'endMs' => $change->ends_at?->getTimestampMs(),
                'ongoing' => false,
                'title' => $change->title,
                'device' => $change->ticket?->asset?->name,
                'detail' => $change->plan,
                'meta' => ucfirst((string) $change->risk).' risk change'.($change->decided_by_name ? " · Approved by {$change->decided_by_name}" : ''),
                'ticketNumber' => $change->ticket?->number,
                'ticketUrl' => $ticketUrl,
                'url' => $ticketUrl,
                'deviceUrl' => null,
                'librenmsUrl' => null,
            ];
        }

        $windows = MaintenanceWindow::query()
            ->where('telco_id', $telco->id)
            ->where('starts_at', '<=', $end)
            ->where('ends_at', '>=', $start)
            ->orderBy('starts_at')
            ->get();

        foreach ($windows as $window) {
            $items[] = [
                'id' => "maint-{$window->id}",
                'kind' => 'maintenance',
                'lane' => 'ops',
                'severity' => 'info',
                'startMs' => $window->starts_at->getTimestampMs(),
                'endMs' => $window->ends_at->getTimestampMs(),
                'ongoing' => $now->betweenIncluded($window->starts_at, $window->ends_at),
                'title' => $window->title,
                'device' => null,
                'detail' => $window->details,
                'meta' => 'Maintenance · '.$this->duration($window->starts_at, $window->ends_at).($window->approved_by ? " · Approved by {$window->approved_by}" : ''),
                'ticketNumber' => null,
                'ticketUrl' => null,
                'url' => null,
                'deviceUrl' => null,
                'librenmsUrl' => null,
            ];
        }

        usort($items, fn (array $a, array $b): int => $a['startMs'] <=> $b['startMs']);

        return $items;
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
