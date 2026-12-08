<?php

namespace App\Services\Billing;

use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Models\Retainer;
use App\Models\Telco;
use App\Models\TimeEntry;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What each company owes us and has paid. The only code that writes money records. */
class Ledger
{
    public const PROOF_DISK = 'local';

    public const PROOF_DIR = 'payment-proofs';

    /** Stops a mistyped start date from adding years of charges. */
    private const OLDEST_START_MONTHS = 12;

    public static function pesos(int $centavos): string
    {
        return ($centavos < 0 ? '-' : '').'₱'.number_format(abs($centavos) / 100, 2);
    }

    public static function centavos(string|int|float|null $pesos): int
    {
        return (int) round((float) $pesos * 100);
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(now(config('app.display_timezone'))->toDateString());
    }

    /** @param  array<string, mixed>  $data  The amount is in pesos. */
    public function record(Telco $telco, TransactionType $type, array $data, User $actor): Transaction
    {
        $this->authorize($actor);
        $amount = self::centavos($data['amount'] ?? 0);

        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
        }

        if (filled($data['proof_path'] ?? null) && (! str_starts_with($data['proof_path'], self::PROOF_DIR.'/') || str_contains($data['proof_path'], '..'))) {
            throw ValidationException::withMessages(['proof_path' => 'Upload the proof again.']);
        }

        return DB::transaction(function () use ($telco, $type, $data, $amount, $actor): Transaction {
            // One at a time per company, so a double click can't record a payment twice.
            Telco::whereKey($telco->id)->lockForUpdate()->first();

            if (filled($data['reference'] ?? null) && $telco->transactions()->whereNull('voided_at')->where(['type' => $type, 'reference' => $data['reference']])->exists()) {
                throw ValidationException::withMessages(['reference' => "There is already an entry with reference {$data['reference']}."]);
            }

            return $telco->transactions()->create([
                ...Arr::only($data, ['occurred_on', 'due_on', 'period_start', 'period_end', 'method', 'reference', 'note', 'proof_path']),
                'due_on' => $type === TransactionType::Charge ? ($data['due_on'] ?? $data['occurred_on']) : null,
                'type' => $type, 'amount' => $amount, 'created_by_id' => $actor->id,
            ]);
        });
    }

    public function void(Transaction $transaction, string $reason, User $actor): void
    {
        $this->authorize($actor);

        if (! $transaction->voided_at) {
            $transaction->update(['voided_at' => now(), 'voided_by_id' => $actor->id, 'void_reason' => $reason]);
        }
    }

    /** Saves the agreement and adds any charges it already calls for. @param array<string, mixed> $data The amount is in pesos. */
    public function saveRetainer(Telco $telco, array $data, User $actor): Retainer
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($telco, $data): Retainer {
            $retainer = $this->fillRetainer($telco->retainer()->lockForUpdate()->first() ?? new Retainer(['telco_id' => $telco->id]), $data);

            if ($problem = $this->problemWith($retainer)) {
                throw ValidationException::withMessages(['starts_on' => $problem]);
            }

            $retainer->save();
            $this->addCharges($retainer);

            return $retainer;
        });
    }

    /** @param  array<string, mixed>  $data  The amount is in pesos. */
    public function fillRetainer(Retainer $retainer, array $data): Retainer
    {
        return $retainer->fill([...Arr::only($data, ['cycle', 'due_day', 'starts_on', 'ends_on', 'included_hours', 'notes']), 'amount' => self::centavos($data['amount'] ?? 0)]);
    }

    /** Adds every charge that has come due under a retainer, and says how many. */
    public function addCharges(Retainer $retainer): int
    {
        return DB::transaction(function () use ($retainer): int {
            $retainer = Retainer::lockForUpdate()->findOrFail($retainer->id);
            $periods = $this->uncharged($retainer);

            foreach ($periods as $period) {
                $retainer->charges()->create([
                    'telco_id' => $retainer->telco_id, 'type' => TransactionType::Charge, 'amount' => $retainer->amount, 'occurred_on' => $period['start'],
                    'due_on' => $period['due'], 'period_start' => $period['start'], 'period_end' => $period['end'], 'note' => "{$retainer->cycle->getLabel()} retainer",
                ]);
            }

            return count($periods);
        });
    }

    /**
     * Periods that have started but have no charge. A cancelled charge still counts as charged.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, due: CarbonImmutable}>
     */
    public function uncharged(Retainer $retainer): array
    {
        $periods = [];
        $start = $this->lastCharged($retainer)?->addDay()->max($retainer->starts_on) ?? $retainer->starts_on;

        while ($start->lte(self::today()) && (! $retainer->ends_on || $start->lte($retainer->ends_on))) {
            $next = $this->onDay($start->startOfMonth()->addMonths($retainer->cycle->months()), $retainer->starts_on->day);
            $due = $this->onDay($start, $retainer->due_day);
            $periods[] = ['start' => $start, 'end' => $next->subDay(), 'due' => $due->lt($start) ? $this->onDay($start->startOfMonth()->addMonth(), $retainer->due_day) : $due];
            $start = $next;
        }

        return $periods;
    }

    /** A company back from the archive isn't charged for the time it was away. */
    public function skipMissed(Retainer $retainer): void
    {
        $periods = $this->uncharged($retainer);

        if (count($periods) > 1) {
            $retainer->update(['starts_on' => end($periods)['start']]);
        }
    }

    /**
     * Payments cover the oldest charges first.
     *
     * @return array{balance: int, overdue: int, status: PaymentStatus, unpaid: array<int, int>} In centavos; unpaid is what is left of each charge, by ID.
     */
    public function account(Telco $telco): array
    {
        $entries = $telco->transactions->whereNull('voided_at');
        $charges = $entries->where('type', TransactionType::Charge)->sortBy([['due_on', 'asc'], ['id', 'asc']]);
        $balance = $entries->sum(fn (Transaction $t) => $t->signedAmount());
        $paid = max(0, $charges->sum('amount') - $balance);
        $unpaid = [];
        $overdue = 0;
        $isPartlyPaid = false;

        foreach ($charges as $charge) {
            $covered = min($paid, $charge->amount);
            $paid -= $covered;
            $unpaid[$charge->id] = $charge->amount - $covered;
            $overdue += $charge->due_on->lt(self::today()) ? $unpaid[$charge->id] : 0;
            $isPartlyPaid = $isPartlyPaid || ($covered > 0 && $covered < $charge->amount);
        }

        return ['balance' => $balance, 'overdue' => $overdue, 'unpaid' => $unpaid, 'status' => match (true) {
            $entries->isEmpty() => PaymentStatus::Nothing,
            $balance <= 0 => PaymentStatus::Paid,
            $overdue > 0 => PaymentStatus::Overdue,
            $isPartlyPaid => PaymentStatus::PartlyPaid,
            default => PaymentStatus::Unpaid,
        }];
    }

    /**
     * Unpaid charges admins should hear about today: when due, when late, then weekly.
     *
     * @return Collection<int, array{telco: Telco, charges: Collection<int, Transaction>, amount: int}>
     */
    public function toChase(): Collection
    {
        $today = self::today();

        return Telco::whereHas('transactions')->with('transactions')->orderBy('name')->get()->map(function (Telco $telco) use ($today): array {
            $unpaid = $this->account($telco)['unpaid'];
            $due = $telco->transactions->filter(fn (Transaction $t) => ($unpaid[$t->id] ?? 0) > 0 && $t->due_on->lte($today));

            return ['telco' => $telco, 'amount' => $due->sum(fn (Transaction $t) => $unpaid[$t->id]), 'charges' => $due->filter(fn (Transaction $t) => ! $t->reminded_on
                || ($t->due_on->lt($today) && $t->reminded_on->lte($t->due_on))
                || $t->reminded_on->lte($today->subWeek()))];
        })->filter(fn (array $row) => $row['charges']->isNotEmpty())->values();
    }

    /** @return array{opening: int, closing: int, rows: list<array{entry: Transaction, balance: int}>} */
    public function statement(Telco $telco, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $entries = $telco->transactions()->whereNull('voided_at')->get()->sortBy([['occurred_on', 'asc'], ['id', 'asc']]);
        $opening = $balance = $entries->filter(fn (Transaction $t) => $t->occurred_on->lt($from))->sum(fn (Transaction $t) => $t->signedAmount());
        $rows = [];

        foreach ($entries->filter(fn (Transaction $t) => $t->occurred_on->betweenIncluded($from, $until)) as $entry) {
            $rows[] = ['entry' => $entry, 'balance' => $balance += $entry->signedAmount()];
        }

        return ['opening' => $opening, 'closing' => $balance, 'rows' => $rows];
    }

    /** Support time logged in the period we are in, or null when there isn't one. */
    public function minutesUsed(Retainer $retainer): ?int
    {
        $today = self::today();
        $period = $retainer->charges()->whereDate('period_start', '<=', $today)->whereDate('period_end', '>=', $today)->first();

        if (! $period) {
            return null;
        }

        $local = fn (CarbonImmutable $day) => CarbonImmutable::parse($day->toDateString(), config('app.display_timezone'));

        return (int) TimeEntry::whereHas('ticket', fn ($query) => $query->where('telco_id', $retainer->telco_id))
            ->whereBetween('created_at', [$local($period->period_start)->utc(), $local($period->period_end)->endOfDay()->utc()])->sum('minutes');
    }

    private function problemWith(Retainer $retainer): ?string
    {
        $last = $this->lastCharged($retainer);

        return match (true) {
            ! $retainer->isDirty('starts_on') => null,
            $retainer->starts_on->lt(self::today()->subMonths(self::OLDEST_START_MONTHS)) => 'Start within the last 12 months. Add anything older as one charge.',
            $last && $retainer->starts_on->lte($last) => "Already charged up to {$last->format('M j, Y')}. Pick a later start.",
            default => null,
        };
    }

    private function lastCharged(Retainer $retainer): ?CarbonImmutable
    {
        return $retainer->exists ? $retainer->charges()->orderByDesc('period_end')->first()?->period_end : null;
    }

    /** That day of the month, or its last day when the month is shorter. */
    private function onDay(CarbonImmutable $month, int $day): CarbonImmutable
    {
        return $month->setDay(min($day, $month->daysInMonth));
    }

    private function authorize(User $actor): void
    {
        if ($actor->cannot('create', Transaction::class)) {
            throw new AuthorizationException;
        }
    }
}
