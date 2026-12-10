<?php

namespace App\Services\Billing;

use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionType;
use App\Models\PaymentSubmission;
use App\Models\Project;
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

        [$retainerId, $projectId] = $this->accountIds($telco, $data['for'] ?? null);

        return DB::transaction(function () use ($telco, $type, $data, $amount, $actor, $retainerId, $projectId): Transaction {
            // One at a time per company, so a double click can't record a payment twice.
            Telco::whereKey($telco->id)->lockForUpdate()->first();

            if (filled($data['reference'] ?? null) && $telco->transactions()->whereNull('voided_at')->where(['type' => $type, 'reference' => $data['reference']])->exists()) {
                throw ValidationException::withMessages(['reference' => "There is already an entry with reference {$data['reference']}."]);
            }

            return $telco->transactions()->create([
                ...Arr::only($data, ['occurred_on', 'due_on', 'period_start', 'period_end', 'method', 'reference', 'note', 'proof_path']),
                'retainer_id' => $retainerId, 'project_id' => $projectId,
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

    /**
     * Saves the agreement and adds any charges it already calls for. Without a retainer, adds a new one.
     *
     * @param  array<string, mixed>  $data  The amount is in pesos.
     */
    public function saveRetainer(Telco $telco, array $data, User $actor, ?Retainer $retainer = null): Retainer
    {
        $this->authorize($actor);
        abort_if($retainer && $retainer->telco_id !== $telco->id, 404);
        $this->checkPayee($data['payee_id'] ?? null);
        $split = blank($data['payee_id'] ?? null) ? $this->checkSplit($data['split'] ?? []) : null;

        return DB::transaction(function () use ($telco, $data, $retainer, $split): Retainer {
            $retainer = $this->fillRetainer($retainer ? Retainer::lockForUpdate()->findOrFail($retainer->id) : new Retainer(['telco_id' => $telco->id]), $data)
                ->fill(['title' => $data['title'] ?? null, 'payee_id' => ($data['payee_id'] ?? null) ?: null, 'split' => $split]);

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
                $retainer->entries()->create([
                    'telco_id' => $retainer->telco_id, 'type' => TransactionType::Charge, 'amount' => $retainer->amount, 'occurred_on' => $period['start'],
                    'due_on' => $period['due'], 'period_start' => $period['start'], 'period_end' => $period['end'], 'note' => $retainer->name(),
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
     * What a company owes, for each retainer and project and in total. A payment for a retainer or project
     * covers its oldest charges first. One for nothing in particular covers the oldest charges anywhere.
     *
     * @return array{balance: int, overdue: int, status: PaymentStatus, unpaid: array<int, int>, accounts: array<string, array{balance: int, overdue: int}>}
     *                                                                                                                                                       In centavos; unpaid is what is left of each charge, by ID. Accounts are keyed "retainer:1", "project:2" and "other".
     */
    public function account(Telco $telco): array
    {
        $entries = $telco->transactions->whereNull('voided_at');
        $charges = $entries->where('type', TransactionType::Charge)->sortBy([['due_on', 'asc'], ['id', 'asc']]);
        $credit = fn (Collection $entries) => -$entries->reject(fn (Transaction $t) => $t->type === TransactionType::Charge)->sum(fn (Transaction $t) => $t->signedAmount());
        $unpaid = $charges->mapWithKeys(fn (Transaction $t) => [$t->id => $t->amount])->all();
        $accounts = [];

        // Each retainer's and project's own payments first.
        foreach ($entries->groupBy(fn (Transaction $t) => $t->account() ?? 'other') as $key => $own) {
            if ($key === 'other') {
                continue;
            }

            $left = $credit($own);

            foreach ($charges->filter(fn (Transaction $t) => $t->account() === $key) as $charge) {
                $covered = max(0, min($left, $unpaid[$charge->id]));
                $unpaid[$charge->id] -= $covered;
                $left -= $covered;
            }

            $accounts[$key] = ['advance' => $left];
        }

        // Then the rest, oldest due first, wherever it is owed.
        $left = $credit($entries->filter(fn (Transaction $t) => $t->account() === null));

        foreach ($charges as $charge) {
            $covered = max(0, min($left, $unpaid[$charge->id]));
            $unpaid[$charge->id] -= $covered;
            $left -= $covered;
        }

        $today = self::today();
        $overdueOf = fn (Collection $charges) => $charges->sum(fn (Transaction $t) => $t->due_on->lt($today) ? $unpaid[$t->id] : 0);
        $balance = $entries->sum(fn (Transaction $t) => $t->signedAmount());
        $isPartlyPaid = $charges->contains(fn (Transaction $t) => $unpaid[$t->id] > 0 && $unpaid[$t->id] < $t->amount);
        $overdue = $overdueOf($charges);

        foreach ($charges->groupBy(fn (Transaction $t) => $t->account() ?? 'other') as $key => $own) {
            $accounts[$key] = ['balance' => $own->sum(fn (Transaction $t) => $unpaid[$t->id]) - max(0, $accounts[$key]['advance'] ?? 0), 'overdue' => $overdueOf($own)];
        }

        $accounts = array_map(fn (array $a) => ['balance' => $a['balance'] ?? -max(0, $a['advance'] ?? 0), 'overdue' => $a['overdue'] ?? 0], $accounts);
        $accounts['other'] = ['balance' => $balance - collect($accounts)->except('other')->sum('balance'), 'overdue' => $accounts['other']['overdue'] ?? 0];

        return ['balance' => $balance, 'overdue' => $overdue, 'unpaid' => $unpaid, 'accounts' => $accounts, 'status' => match (true) {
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

    /**
     * Saves a project and its stages. A stage nothing has been paid on yet can change or go: it is cancelled
     * and, when changed, added again. A stage with any payment on it stays as it is.
     *
     * @param  array{title: string, description?: ?string, payee_id?: ?int, agreed_on: string, stages: list<array{id?: ?int, label?: ?string, amount: string|float|int, due_on: string}>}  $data  Amounts in pesos.
     */
    public function saveProject(Telco $telco, array $data, User $actor, ?Project $project = null): Project
    {
        $this->authorize($actor);
        abort_if($project && $project->telco_id !== $telco->id, 404);
        $this->checkPayee($data['payee_id'] ?? null);
        $stages = collect($data['stages'] ?? [])->values();

        if ($stages->isEmpty()) {
            throw ValidationException::withMessages(['stages' => 'Add at least one payment.']);
        }

        if ($stages->contains(fn (array $stage) => self::centavos($stage['amount'] ?? 0) < 1 || blank($stage['due_on'] ?? null))) {
            throw ValidationException::withMessages(['stages' => 'Each payment needs an amount above zero and a due date.']);
        }

        return DB::transaction(function () use ($telco, $data, $actor, $project, $stages): Project {
            Telco::whereKey($telco->id)->lockForUpdate()->first();
            $project ??= new Project(['telco_id' => $telco->id, 'created_by_id' => $actor->id]);
            $project->fill(['title' => $data['title'], 'description' => $data['description'] ?? null, 'payee_id' => ($data['payee_id'] ?? null) ?: null, 'agreed_on' => $data['agreed_on']])->save();

            $unpaid = $this->account(Telco::with('transactions')->findOrFail($telco->id))['unpaid'];
            $existing = $project->stages()->get()->keyBy('id');
            $kept = [];

            foreach ($stages as $index => $stage) {
                $amount = self::centavos($stage['amount']);
                $label = filled($stage['label'] ?? null) ? trim($stage['label']) : 'Payment '.($index + 1).' of '.$stages->count();
                $old = isset($stage['id']) ? $existing->get((int) $stage['id']) : null;

                if ($old && $old->amount === $amount && $old->due_on->toDateString() === CarbonImmutable::parse($stage['due_on'])->toDateString() && $old->note === $label) {
                    $kept[] = $old->id;

                    continue;
                }

                if ($old) {
                    $this->checkUnpaid($old, $unpaid);
                    $old->update(['voided_at' => now(), 'voided_by_id' => $actor->id, 'void_reason' => 'Changed in the project']);
                    $kept[] = $old->id;
                }

                $project->entries()->create([
                    'telco_id' => $telco->id, 'type' => TransactionType::Charge, 'amount' => $amount, 'note' => $label,
                    'occurred_on' => $project->agreed_on->min(self::today()), 'due_on' => $stage['due_on'], 'created_by_id' => $actor->id,
                ]);
            }

            foreach ($existing->except($kept) as $removed) {
                $this->checkUnpaid($removed, $unpaid);
                $removed->update(['voided_at' => now(), 'voided_by_id' => $actor->id, 'void_reason' => 'Removed from the project']);
            }

            return $project;
        });
    }

    /** Stops the project. Stages nothing was paid on are cancelled; paid ones stay on record. */
    public function cancelProject(Project $project, string $reason, User $actor): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($project, $reason, $actor): void {
            $unpaid = $this->account(Telco::with('transactions')->findOrFail($project->telco_id))['unpaid'];

            foreach ($project->stages()->get() as $stage) {
                if (($unpaid[$stage->id] ?? 0) === $stage->amount) {
                    $stage->update(['voided_at' => now(), 'voided_by_id' => $actor->id, 'void_reason' => "Project cancelled: {$reason}"]);
                }
            }

            $project->update(['cancelled_at' => now()]);
        });
    }

    /**
     * A total split into equal payments, a set number of months apart. Any centavos left over go on the last.
     *
     * @return list<array{label: string, amount: string, due_on: string}>
     */
    public static function equalStages(string|float|int $total, int $count, string $firstDue, int $monthsApart = 1): array
    {
        $centavos = self::centavos($total);
        $count = max(1, min($count, 60));
        $each = intdiv($centavos, $count);
        $first = CarbonImmutable::parse($firstDue);

        return array_map(fn (int $i) => [
            'label' => 'Payment '.($i + 1).' of '.$count,
            'amount' => number_format(($i === $count - 1 ? $centavos - $each * ($count - 1) : $each) / 100, 2, '.', ''),
            'due_on' => $first->addMonthsNoOverflow($i * $monthsApart)->toDateString(),
        ], range(0, $count - 1));
    }

    /**
     * A company's proof of payment. It counts once an admin accepts it.
     *
     * @param  array<string, mixed>  $data  The amount is in pesos.
     */
    public function submitProof(Telco $telco, array $data, User $sender): PaymentSubmission
    {
        abort_unless($sender->isTelcoManager() && $sender->telco_id === $telco->id, 403);
        [$retainerId, $projectId] = $this->accountIds($telco, $data['for'] ?? null);
        $amount = self::centavos($data['amount'] ?? 0);

        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount above zero.']);
        }

        if (blank($data['proof_path'] ?? null) || ! str_starts_with($data['proof_path'], self::PROOF_DIR.'/') || str_contains($data['proof_path'], '..')) {
            throw ValidationException::withMessages(['proof_path' => 'Upload the proof again.']);
        }

        return $telco->paymentSubmissions()->create([
            ...Arr::only($data, ['paid_on', 'method', 'reference', 'note', 'proof_path']),
            'retainer_id' => $retainerId, 'project_id' => $projectId, 'amount' => $amount, 'submitted_by_id' => $sender->id, 'status' => PaymentSubmission::PENDING,
        ]);
    }

    /** Records the payment it shows. The amount may be corrected, in pesos. */
    public function accept(PaymentSubmission $submission, User $actor, string|float|int|null $amount = null): Transaction
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($submission, $actor, $amount): Transaction {
            $submission = PaymentSubmission::withoutGlobalScopes()->lockForUpdate()->findOrFail($submission->id);

            if ($submission->status !== PaymentSubmission::PENDING) {
                throw ValidationException::withMessages(['status' => 'Someone already dealt with this one.']);
            }

            $payment = $this->record($submission->telco, TransactionType::Payment, [
                'amount' => $amount ?? $submission->amount / 100, 'occurred_on' => $submission->paid_on->toDateString(), 'method' => $submission->method,
                'reference' => $submission->reference, 'proof_path' => $submission->proof_path,
                'note' => trim('Sent in the portal by '.($submission->submittedBy?->name ?? 'the company').'. '.$submission->note),
                'for' => $submission->project_id ? "project:{$submission->project_id}" : ($submission->retainer_id ? "retainer:{$submission->retainer_id}" : null),
            ], $actor);

            $submission->update(['status' => PaymentSubmission::ACCEPTED, 'reviewed_by_id' => $actor->id, 'reviewed_at' => now(), 'transaction_id' => $payment->id]);

            return $payment;
        });
    }

    public function reject(PaymentSubmission $submission, string $reason, User $actor): void
    {
        $this->authorize($actor);

        $updated = PaymentSubmission::withoutGlobalScopes()->whereKey($submission->id)->where('status', PaymentSubmission::PENDING)
            ->update(['status' => PaymentSubmission::REJECTED, 'reject_reason' => $reason, 'reviewed_by_id' => $actor->id, 'reviewed_at' => now()]);

        if (! $updated) {
            throw ValidationException::withMessages(['status' => 'Someone already dealt with this one.']);
        }
    }

    /**
     * What a payment can be for: anything owed, or one retainer or project.
     *
     * @return array<string, string>
     */
    public static function accountChoices(Telco $telco, bool $withOther = true): array
    {
        return [
            ...($withOther ? ['' => 'Anything owed, oldest first'] : []),
            ...$telco->retainers()->with('payee')->orderBy('id')->get()->mapWithKeys(fn (Retainer $r) => ["retainer:{$r->id}" => $r->name()])->all(),
            ...$telco->projects()->whereNull('cancelled_at')->orderByDesc('agreed_on')->get()->mapWithKeys(fn (Project $p) => ["project:{$p->id}" => $p->title])->all(),
        ];
    }

    /** Who receives the money: one of our team, or the business. */
    public static function payeeName(?User $payee): string
    {
        return $payee?->name ?? config('app.name');
    }

    /** How the company pays them, as printed on bills. */
    public static function payeeDetails(?User $payee): ?string
    {
        return $payee ? ($payee->payment_details ?: null) : (config('support.billing.payment_details') ?: null);
    }

    /**
     * Who may be paid: our active staff.
     *
     * @return array<int, string>
     */
    public static function payeeChoices(): array
    {
        return User::whereNull('telco_id')->whereIn('role', Role::staff())->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array{?int, ?int} the retainer and project a payment is for */
    private function accountIds(Telco $telco, ?string $for): array
    {
        if (blank($for)) {
            return [null, null];
        }

        [$kind, $id] = array_pad(explode(':', $for, 2), 2, null);

        return match (true) {
            $kind === 'retainer' && Retainer::withoutGlobalScopes()->whereKey((int) $id)->where('telco_id', $telco->id)->exists() => [(int) $id, null],
            $kind === 'project' && Project::withoutGlobalScopes()->whereKey((int) $id)->where('telco_id', $telco->id)->exists() => [null, (int) $id],
            default => throw ValidationException::withMessages(['for' => 'Choose what it is for again.']),
        };
    }

    private function checkPayee(mixed $payeeId): void
    {
        if (filled($payeeId) && ! array_key_exists((int) $payeeId, self::payeeChoices())) {
            throw ValidationException::withMessages(['payee_id' => 'Choose someone on our team.']);
        }
    }

    /**
     * How the business shares a retainer among our team. Only our staff see it.
     *
     * @param  list<array{user_id?: mixed, percent?: mixed}>|null  $split
     * @return list<array{user_id: int, percent: float}>|null
     */
    private function checkSplit(?array $split): ?array
    {
        $split = collect($split ?? [])->filter(fn ($row) => filled($row['user_id'] ?? null))
            ->map(fn ($row) => ['user_id' => (int) $row['user_id'], 'percent' => round((float) ($row['percent'] ?? 0), 2)])->values();

        if ($split->contains(fn ($row) => ! array_key_exists($row['user_id'], self::payeeChoices()) || $row['percent'] <= 0)
            || $split->sum('percent') > 100 || $split->pluck('user_id')->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['split' => 'Each share needs someone on our team, once each, and the shares can add up to 100% at most.']);
        }

        return $split->isEmpty() ? null : $split->all();
    }

    /** @param  array<int, int>  $unpaid */
    private function checkUnpaid(Transaction $stage, array $unpaid): void
    {
        if (($unpaid[$stage->id] ?? 0) !== $stage->amount) {
            throw ValidationException::withMessages(['stages' => "\"{$stage->note}\" has a payment on it, so it can't change. Add a discount or correction instead."]);
        }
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
