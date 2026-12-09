<?php

namespace App\Services\Support;

use App\Enums\TicketStatus;
use App\Models\Holiday;
use App\Models\SlaTarget;
use App\Models\Ticket;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Works out when a ticket's response and fix are due. */
class SlaClock
{
    /** The company has the ball, or nobody does. Waiting on a vendor is still our time. */
    private const STOPPED = [TicketStatus::WaitingTelco, TicketStatus::Resolved, TicketStatus::Closed];

    private const MAX_DAYS = 800;

    /** @var array<string, true>|null */
    private ?array $holidays = null;

    public function refresh(Ticket $ticket): void
    {
        $times = $this->times($ticket);
        $ticket->update(['response_due_at' => $times['response_due'] ?? null, 'resolve_due_at' => $times['resolve_due'] ?? null]);
    }

    /** @return array{}|array{response_warn: CarbonImmutable, response_due: CarbonImmutable, resolve_warn: CarbonImmutable, resolve_due: CarbonImmutable} */
    public function times(Ticket $ticket): array
    {
        $target = SlaTarget::for($ticket);

        if (! $target) {
            return [];
        }

        $stopped = $this->stoppedSeconds($ticket, $target->business_hours);
        $at = fn (int $minutes, float $share = 1) => $this->add($ticket->created_at, (int) ($minutes * 60 * $share) + $stopped, $target->business_hours);

        $warnAt = config('support.late.warn_percent') / 100;

        return [
            'response_warn' => $at($target->response_minutes, $warnAt),
            'response_due' => $at($target->response_minutes),
            'resolve_warn' => $at($target->resolve_minutes, $warnAt),
            'resolve_due' => $at($target->resolve_minutes),
        ];
    }

    public function add(CarbonInterface $from, int $seconds, bool $businessHours): CarbonImmutable
    {
        $from = CarbonImmutable::instance($from);

        if (! $businessHours) {
            return $from->addSeconds($seconds);
        }

        foreach ($this->windows($from, $from->addDays(self::MAX_DAYS)) as [$start, $end]) {
            $available = (int) $start->diffInSeconds($end);

            if ($seconds <= $available) {
                return $start->addSeconds($seconds)->utc();
            }

            $seconds -= $available;
        }

        return $from->addSeconds($seconds);
    }

    public function between(CarbonInterface $from, CarbonInterface $to, bool $businessHours): int
    {
        $from = CarbonImmutable::instance($from);
        $to = CarbonImmutable::instance($to);

        if ($to->lte($from)) {
            return 0;
        }

        if (! $businessHours) {
            return (int) $from->diffInSeconds($to);
        }

        $total = 0;

        foreach ($this->windows($from, $to) as [$start, $end]) {
            $total += (int) $start->diffInSeconds($end);
        }

        return $total;
    }

    /** Finished pauses only: while one is running, nothing is due. */
    private function stoppedSeconds(Ticket $ticket, bool $businessHours): int
    {
        $total = 0;
        $since = null;

        foreach ($ticket->events()->withoutGlobalScopes()->where('type', 'status_changed')->orderBy('id')->get() as $event) {
            $to = TicketStatus::tryFrom($event->data['to'] ?? '');

            // Counted at every change, so a ticket resolved while waiting on the company isn't called late.
            if ($since) {
                $total += $this->between($since, $event->created_at, $businessHours);
            }

            $since = in_array($to, self::STOPPED, true) ? $event->created_at : null;
        }

        return $total;
    }

    /** @return \Generator<array{CarbonImmutable, CarbonImmutable}> each stretch of working time between two moments */
    private function windows(CarbonImmutable $from, CarbonImmutable $to): \Generator
    {
        $hours = config('support.business');
        $this->holidays ??= Holiday::pluck('date')->mapWithKeys(fn ($date) => [CarbonImmutable::parse($date)->toDateString() => true])->all();

        for ($day = $from->setTimezone(config('app.display_timezone'))->startOfDay(); $day->lt($to); $day = $day->addDay()) {
            if (! in_array($day->dayOfWeekIso, $hours['days'], true) || isset($this->holidays[$day->toDateString()])) {
                continue;
            }

            $start = $day->setTimeFromTimeString($hours['start'])->max($from);
            $end = $day->setTimeFromTimeString($hours['end'])->min($to);

            if ($start->lt($end)) {
                yield [$start, $end];
            }
        }
    }
}
