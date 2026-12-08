<?php

namespace App\Services\Reports;

use App\Enums\ChangeStatus;
use App\Enums\Role;
use App\Enums\Severity;
use App\Models\ChangeRequest;
use App\Models\MonthlyReport;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\User;
use App\Notifications\CompanyNotice;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

class MonthlyReports
{
    /** Makes the draft, or recalculates it. A shared report never changes. */
    public function draft(Telco $telco, CarbonImmutable $month): MonthlyReport
    {
        $month = $month->startOfMonth();
        $report = MonthlyReport::where('telco_id', $telco->id)->whereDate('month', $month->toDateString())->first()
            ?? new MonthlyReport(['telco_id' => $telco->id, 'month' => $month->toDateString()]);

        if (! $report->shared_at) {
            $report->fill(['data' => $this->numbers($telco, $month)])->save();
        }

        return $report;
    }

    public function share(MonthlyReport $report, User $actor): void
    {
        if ($actor->cannot('update', $report)) {
            throw new AuthorizationException;
        }

        $report->update(['shared_at' => now(), 'shared_by_id' => $actor->id]);
        $managers = User::where('telco_id', $report->telco_id)->where('role', Role::TelcoManager)->where('is_active', true)->whereNotNull('email_verified_at')->get();
        Notification::send($managers, new CompanyNotice("Your support report for {$report->month->format('F Y')}", 'It covers the tickets we handled, how quickly, and anything that kept coming back.', url('/portal/reports'), 'Open report'));
    }

    /** @return array<string, mixed> */
    private function numbers(Telco $telco, CarbonImmutable $month): array
    {
        $start = CarbonImmutable::parse($month->toDateString(), config('app.display_timezone'))->startOfMonth();
        $span = [$start->utc(), $start->endOfMonth()->utc()];
        // Merged tickets are counted once, as the ticket they became.
        $tickets = fn () => Ticket::where('telco_id', $telco->id)->whereNull('merged_into_id');
        $opened = $tickets()->whereBetween('created_at', $span)->with(['issueType', 'asset'])->get();
        $done = $tickets()->whereBetween('resolved_at', $span)->get();
        $answered = $opened->whereNotNull('first_responded_at');
        $rated = $done->whereNotNull('rating');
        $count = fn (Collection $items) => $items->countBy()->sortDesc()->all();

        return [
            'opened' => $opened->count(),
            'resolved' => $done->count(),
            'still_open' => $tickets()->active()->where('created_at', '<=', $span[1])->count(),
            'response_minutes' => $this->median($answered->map(fn (Ticket $t) => $t->created_at->diffInMinutes($t->first_responded_at))),
            'resolve_minutes' => $this->median($done->map(fn (Ticket $t) => $t->created_at->diffInMinutes($t->resolved_at))),
            'response_on_time' => $this->share100($answered->whereNotNull('response_due_at'), fn (Ticket $t) => $t->first_responded_at->lte($t->response_due_at)),
            'resolve_on_time' => $this->share100($done->whereNotNull('resolve_due_at'), fn (Ticket $t) => $t->resolved_at->lte($t->resolve_due_at)),
            'rating' => $rated->isEmpty() ? null : round($rated->avg('rating'), 1),
            'ratings' => $rated->count(),
            'minutes' => (int) TimeEntry::whereHas('ticket', fn ($query) => $query->where('telco_id', $telco->id))->whereBetween('created_at', $span)->sum('minutes'),
            'changes' => ChangeRequest::where('telco_id', $telco->id)->where('status', ChangeStatus::Approved)->whereBetween('decided_at', $span)->count(),
            'severities' => collect(Severity::cases())->mapWithKeys(fn (Severity $s) => [$s->getLabel() => $opened->where('severity', $s)->count()])->all(),
            'issues' => $count($opened->map(fn (Ticket $t) => $t->issueType?->name ?? 'Other')),
            'devices' => array_slice(array_filter($count($opened->map(fn (Ticket $t) => $t->asset?->name)->filter()), fn (int $n) => $n > 1), 0, 5),
            'urgent' => $opened->whereIn('severity', [Severity::S1, Severity::S2])->sortBy('created_at')->take(15)->map(fn (Ticket $t) => [
                'number' => $t->number, 'subject' => $t->subject, 'opened' => $t->created_at->toIso8601String(),
                'minutes' => $t->resolved_at ? (int) $t->created_at->diffInMinutes($t->resolved_at) : null,
            ])->values()->all(),
        ];
    }

    private function median(Collection $values): ?int
    {
        return $values->isEmpty() ? null : (int) floor($values->median());
    }

    /** @return ?int percent, or null when there was nothing to measure */
    private function share100(Collection $tickets, \Closure $met): ?int
    {
        return $tickets->isEmpty() ? null : (int) floor($tickets->filter($met)->count() / $tickets->count() * 100);
    }

    public static function duration(?int $minutes): string
    {
        return match (true) {
            $minutes === null => 'None yet',
            $minutes < 60 => "{$minutes} min",
            $minutes < 2880 => intdiv($minutes, 60).' h'.($minutes % 60 ? ' '.($minutes % 60).' min' : ''),
            default => round($minutes / 1440, 1).' days',
        };
    }
}
