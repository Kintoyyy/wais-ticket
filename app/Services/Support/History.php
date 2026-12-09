<?php

namespace App\Services\Support;

use App\Enums\ChangeStatus;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\MaintenanceWindow;
use App\Models\MonitorAlert;
use App\Models\Outage;
use App\Models\Telco;
use App\Models\Ticket;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Everything that has happened to a company, or to one of its devices, newest first. */
class History
{
    public const KINDS = [
        'ticket' => 'Tickets',
        'alert' => 'LibreNMS alerts',
        'outage' => 'Outages',
        'change' => 'Approved changes',
        'maintenance' => 'Maintenance',
    ];

    private const RELATIONS = [
        'ticket' => ['asset.connection', 'assignee', 'issueType', 'outage'],
        'alert' => ['asset', 'ticket', 'connection'],
        'outage' => [],
        'change' => ['ticket.asset.connection'],
        'maintenance' => [],
    ];

    /**
     * @param  array{kind?: ?string, search?: ?string, from?: ?string, until?: ?string}  $filters  Dates are Y-m-d, in the timezone staff see.
     * @return LengthAwarePaginator<int, array{kind: string, at: CarbonInterface, record: Model}>
     */
    public function page(Telco|Asset $for, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $queries = $this->queries($for, trim((string) ($filters['search'] ?? '')));

        if (isset($queries[$filters['kind'] ?? ''])) {
            $queries = [$filters['kind'] => $queries[$filters['kind']]];
        }

        $union = null;

        foreach ($queries as $kind => [$query, $date]) {
            $select = $query->selectRaw("'{$kind}' as kind, id, {$date} as happened_at")->toBase();
            $union = $union ? $union->unionAll($select) : $select;
        }

        $page = DB::query()->fromSub($union, 'history')
            // Planned work isn't history yet.
            ->where('happened_at', '<=', now())
            ->when($this->date($filters['from'] ?? null), fn ($q, Carbon $day) => $q->where('happened_at', '>=', $day->startOfDay()->utc()))
            ->when($this->date($filters['until'] ?? null), fn ($q, Carbon $day) => $q->where('happened_at', '<=', $day->endOfDay()->utc()))
            ->orderByDesc('happened_at')->orderBy('kind')->orderByDesc('id')
            ->paginate($perPage);

        $records = $page->getCollection()->groupBy('kind')
            ->map(fn (Collection $rows, string $kind) => $queries[$kind][0]->getModel()->newQuery()->with(self::RELATIONS[$kind])->findMany($rows->pluck('id'))->keyBy('id'));

        return $page->through(fn (object $row) => ['kind' => $row->kind, 'at' => Carbon::parse($row->happened_at, 'UTC'), 'record' => $records[$row->kind][$row->id]]);
    }

    /** @return array{tickets: int, alerts: int, minutes: int, common: ?string, last: ?CarbonInterface} */
    public function deviceSummary(Asset $asset): array
    {
        $since = now()->subYear();
        $tickets = $asset->tickets()->whereNull('merged_into_id')->where('created_at', '>=', $since)->with('issueType')->get();
        $alerts = $asset->alerts()->where(fn (Builder $q) => $q->where('raised_at', '>=', $since)->orWhere('cleared_at', '>=', $since)->orWhereNull('cleared_at'))->orderBy('raised_at')->get();

        $problems = $tickets->pluck('issueType.name')->concat($alerts->pluck('rule_name'))->filter()->countBy()->sortDesc();

        return [
            'tickets' => $tickets->count(),
            'alerts' => $alerts->count(),
            'minutes' => $this->minutesCritical($alerts->where('severity', 'critical'), $since),
            'common' => $problems->isEmpty() ? null : "{$problems->keys()->first()} ({$problems->first()})",
            'last' => collect([$asset->tickets()->whereNull('merged_into_id')->max('created_at'), $asset->alerts()->max('raised_at')])
                ->filter()->map(fn (string $at) => Carbon::parse($at, 'UTC'))->max(),
        ];
    }

    /** @return array<string, array{Builder, string}> The query for each kind, and the column that dates it. */
    private function queries(Telco|Asset $for, string $search): array
    {
        $device = $for instanceof Asset ? $for->id : null;
        $telco = $device ? $for->telco_id : $for->id;
        $ours = fn (Builder $q) => $q->where('telco_id', $telco)->when($device, fn (Builder $q) => $q->where('asset_id', $device));
        $like = fn (Builder $query, array $columns, array $relations = []) => $query->when($search !== '', fn (Builder $query) => $query->where(function (Builder $q) use ($search, $columns, $relations): void {
            foreach ($columns as $column) {
                $q->orWhereLike($column, "%{$search}%");
            }

            foreach ($relations as $relation => $column) {
                $q->orWhereHas($relation, fn (Builder $q) => $q->whereLike($column, "%{$search}%"));
            }
        }));

        $queries = [
            'ticket' => [$like(Ticket::query()->tap($ours)->whereNull('merged_into_id'), ['subject', 'number', 'resolution'], ['asset' => 'name', 'issueType' => 'name']), 'created_at'],
            'alert' => [$like(MonitorAlert::query()->tap($ours), ['rule_name'], ['asset' => 'name']), 'raised_at'],
            'outage' => [$like(Outage::whereHas('tickets', $ours), ['title', 'root_cause']), 'created_at'],
            'change' => [$like(ChangeRequest::where('status', ChangeStatus::Approved)->whereHas('ticket', $ours), ['title', 'plan']), 'coalesce(starts_at, decided_at)'],
        ];

        // Maintenance is planned for a whole company, not for one device.
        return $device ? $queries : [...$queries, 'maintenance' => [$like(MaintenanceWindow::where('telco_id', $telco), ['title', 'details']), 'starts_at']];
    }

    /** Overlapping alerts count once. @param Collection<int, MonitorAlert> $alerts Oldest first. */
    private function minutesCritical(Collection $alerts, CarbonInterface $since): int
    {
        $total = 0;
        $covered = $since;

        foreach ($alerts as $alert) {
            $start = $alert->raised_at->max($covered);
            $end = $alert->cleared_at ?? now();

            if ($end->gt($start)) {
                $total += $start->diffInMinutes($end);
                $covered = $end;
            }
        }

        return (int) round($total);
    }

    private function date(?string $day): ?Carbon
    {
        return filled($day) && Carbon::canBeCreatedFromFormat($day, 'Y-m-d') ? Carbon::createFromFormat('Y-m-d', $day, config('app.display_timezone')) : null;
    }
}
