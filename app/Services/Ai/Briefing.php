<?php

namespace App\Services\Ai;

use App\Enums\TicketStatus;
use App\Enums\TransactionType;
use App\Models\AiNote;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\Holiday;
use App\Models\LibrenmsConnection;
use App\Models\MaintenanceWindow;
use App\Models\MonitorAlert;
use App\Models\OnCallShift;
use App\Models\Outage;
use App\Models\PaymentSubmission;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Billing\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Each working morning, a summary for one of our team: their tickets, how the networks are and what changed,
 * and what to do today. The AI writes it when it is on; the facts are always there underneath.
 */
class Briefing
{
    private const MAX_ITEMS = 15;

    public function __construct(private Assistant $assistant) {}

    public static function isWorkingDay(CarbonImmutable $day): bool
    {
        return in_array($day->dayOfWeekIso, array_map('intval', (array) config('support.business.days')), true)
            && ! Holiday::whereDate('date', $day->toDateString())->exists();
    }

    /** The morning of the working day before, so Monday's covers the weekend. */
    public static function since(CarbonImmutable $now): CarbonImmutable
    {
        $day = $now->subDay();

        for ($i = 0; $i < 14 && ! self::isWorkingDay($day); $i++) {
            $day = $day->subDay();
        }

        return $day->setTimeFromTimeString(config('support.briefing.at'));
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.display_timezone'));
    }

    /**
     * Today's briefing for the person, written once and kept for the day.
     *
     * @return array{headline: ?string, summary: ?string, todo: list<string>, watch: list<string>, facts: array<string, mixed>, written_at: string, by_ai: bool, ai_error: ?string}
     */
    public function for(User $user, bool $fresh = false): array
    {
        $key = "briefing.{$user->id}.".self::today()->toDateString();

        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $briefing = $this->write($user);
        Cache::put($key, $briefing, now()->addHours(36));

        return $briefing;
    }

    /** @return array{headline: ?string, summary: ?string, todo: list<string>, watch: list<string>, facts: array<string, mixed>, written_at: string, by_ai: bool, ai_error: ?string} */
    public function write(User $user): array
    {
        $facts = $this->facts($user);
        $written = ['headline' => null, 'summary' => null, 'todo' => [], 'watch' => []];
        $error = null;

        if (Assistant::enabled()) {
            try {
                // It holds no one's name, only companies, devices and tickets.
                $written = $this->assistant->brief(self::withoutLinks($facts));
            } catch (AiException $e) {
                // The facts still go out; the AI's part is only a bonus.
                $error = $e->getMessage();
            }
        }

        return [...$written, 'facts' => $facts, 'written_at' => now()->toIso8601String(), 'by_ai' => $written['headline'] !== null, 'ai_error' => $error];
    }

    /**
     * Drops what only the page and email use to link things, such as "_id".
     *
     * @param  array<mixed>  $facts
     * @return array<mixed>
     */
    public static function withoutLinks(array $facts): array
    {
        return collect($facts)->reject(fn ($value, $key) => is_string($key) && str_starts_with($key, '_'))
            ->map(fn ($value) => is_array($value) ? self::withoutLinks($value) : $value)->all();
    }

    /**
     * What happened since the last working morning and what is waiting, in plain lists.
     *
     * @return array<string, mixed>
     */
    public function facts(User $user): array
    {
        $now = self::today();
        $since = self::since($now);
        $active = Ticket::query()->active()->with('telco');
        $describe = fn (Ticket $t) => [
            '_id' => $t->id, 'ticket' => $t->number, 'company' => $t->telco?->name, 'subject' => $this->assistant->safe($t->subject),
            'status' => $t->status->getLabel(), 'severity' => $t->severity->getLabel(),
            'late' => $t->nextDue()?->isPast() ?? false, 'due' => $t->nextDue()?->timezone($now->timezone)->format('D M j, g:i A'),
            'quiet_for' => $t->last_activity_at ? $t->last_activity_at->diffForHumans(syntax: CarbonImmutable::DIFF_ABSOLUTE) : null,
        ];
        $byWorst = fn (Collection $tickets) => $tickets->sortBy([fn ($a, $b) => strcmp($a->severity->value, $b->severity->value), fn ($a, $b) => ($a->nextDue()?->timestamp ?? PHP_INT_MAX) <=> ($b->nextDue()?->timestamp ?? PHP_INT_MAX)]);

        $mine = $byWorst((clone $active)->where('assignee_id', $user->id)->get());
        $late = $byWorst((clone $active)->late()->get());
        $unassigned = $byWorst((clone $active)->whereNull('assignee_id')->get());
        $alerts = MonitorAlert::query()->unhandled()->with(['telco', 'asset'])->get();
        $down = Asset::whereNull('archived_at')->where('is_up', false)->with('telco')->get()->filter->isInScope();

        return array_filter([
            'today' => $now->format('l, F j, Y'),
            'since' => $since->format('l g:i A'),
            'mine' => [
                'on_call_today' => OnCallShift::where('user_id', $user->id)->where('starts_at', '<', $now->endOfDay())->where('ends_at', '>', $now->startOfDay())->exists(),
                'open_tickets' => $mine->take(self::MAX_ITEMS)->map($describe)->values()->all(),
                'more_open_tickets' => max(0, $mine->count() - self::MAX_ITEMS),
                'waiting_on_me' => $mine->whereIn('status', [TicketStatus::New, TicketStatus::Open, TicketStatus::InProgress])->count(),
            ],
            'tickets' => [
                'open' => (clone $active)->count(),
                'opened_since' => Ticket::where('created_at', '>=', $since)->count(),
                'resolved_since' => Ticket::where('resolved_at', '>=', $since)->count(),
                'late' => $late->take(self::MAX_ITEMS)->map($describe)->values()->all(),
                'late_count' => $late->count(),
                'unassigned' => $unassigned->take(self::MAX_ITEMS)->map($describe)->values()->all(),
                'unassigned_count' => $unassigned->count(),
            ],
            'network' => [
                'devices_down' => $down->take(self::MAX_ITEMS * 2)->map(fn (Asset $a) => ['device' => $a->name, 'company' => $a->telco?->name, 'kind' => $a->os])->values()->all(),
                'devices_down_count' => $down->count(),
                'open_alerts' => $alerts->sortBy('raised_at')->take(self::MAX_ITEMS * 2)->map(fn (MonitorAlert $a) => [
                    'alert' => $a->rule_name, 'severity' => $a->severity, 'device' => $a->asset?->name, 'company' => $a->telco?->name,
                    'since' => $a->raised_at->timezone($now->timezone)->format('D M j, g:i A'), 'ticket' => $a->ticket_id ? Ticket::whereKey($a->ticket_id)->value('number') : null,
                ])->values()->all(),
                'open_alerts_count' => $alerts->count(),
                'alerts_raised_since' => MonitorAlert::where('raised_at', '>=', $since)->count(),
                'alerts_cleared_since' => MonitorAlert::where('cleared_at', '>=', $since)->count(),
                'new_devices_since' => Asset::where('created_at', '>=', $since)->with('telco')->get()->map(fn (Asset $a) => "{$a->name} ({$a->telco?->name})")->take(self::MAX_ITEMS)->all(),
                'removed_devices_since' => Asset::where('archived_at', '>=', $since)->with('telco')->get()->map(fn (Asset $a) => "{$a->name} ({$a->telco?->name})")->take(self::MAX_ITEMS)->all(),
                'monitoring_not_working' => LibrenmsConnection::where('is_enabled', true)->whereNotNull('failing_since')->with('telco')->get()
                    ->map(fn (LibrenmsConnection $c) => "{$c->telco?->name}, since ".$c->failing_since->timezone($now->timezone)->format('D M j, g:i A'))->all(),
                'ai_device_checks' => AiNote::where('subject_type', (new Telco)->getMorphClass())->where('state', AiNote::READY)->where('created_at', '>=', $since)
                    ->latest('id')->get()->unique('subject_id')
                    ->map(fn (AiNote $note) => ['company' => Telco::find($note->subject_id)?->name, 'summary' => $note->result['summary'] ?? null, 'devices_flagged' => count($note->result['devices'] ?? [])])
                    ->filter(fn (array $check) => $check['devices_flagged'] > 0)->values()->all(),
            ],
            'today_planned' => [
                'outages_open' => Outage::whereNull('resolved_at')->pluck('title')->all(),
                'maintenance' => MaintenanceWindow::with('telco')->where('starts_at', '<', $now->endOfDay())->where('ends_at', '>', $now->startOfDay())->get()
                    ->map(fn (MaintenanceWindow $m) => "{$m->telco?->name}: {$m->title}, ".$m->starts_at->timezone($now->timezone)->format('g:i A').' to '.$m->ends_at->timezone($now->timezone)->format('g:i A'))->all(),
                'changes' => ChangeRequest::with('telco')->where('starts_at', '<', $now->endOfDay())->where('ends_at', '>', $now->startOfDay())->get()
                    ->map(fn (ChangeRequest $c) => "{$c->telco?->name}: {$c->title} ({$c->status->getLabel()})")->all(),
            ],
            // Money is for admins.
            'billing' => $user->isAdmin() ? $this->billing() : null,
        ], fn ($value) => $value !== null);
    }

    /** @return array<string, mixed> */
    private function billing(): array
    {
        $ledger = app(Ledger::class);
        $accounts = Telco::whereHas('transactions')->with('transactions')->get()->map(fn (Telco $t) => [$t, $ledger->account($t)]);
        $today = Ledger::today();

        return [
            'overdue' => $accounts->filter(fn ($a) => $a[1]['overdue'] > 0)->map(fn ($a) => "{$a[0]->name}: ".Ledger::pesos($a[1]['overdue']))->values()->all(),
            'due_this_week' => $accounts->flatMap(fn ($a) => $a[0]->transactions->whereNull('voided_at')->where('type', TransactionType::Charge)
                ->filter(fn (Transaction $t) => ($a[1]['unpaid'][$t->id] ?? 0) > 0 && $t->due_on->between($today, $today->addDays(7)))
                ->map(fn (Transaction $t) => "{$a[0]->name}: {$t->billNumber()} ".Ledger::pesos($a[1]['unpaid'][$t->id]).' due '.$t->due_on->format('D M j')))->values()->all(),
            'proof_to_check' => PaymentSubmission::where('status', PaymentSubmission::PENDING)->count(),
        ];
    }
}
