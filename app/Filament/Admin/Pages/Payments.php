<?php

namespace App\Filament\Admin\Pages;

use App\Enums\TransactionType;
use App\Filament\Admin\Resources\TelcoResource;
use App\Models\PaymentSubmission;
use App\Models\Telco;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class Payments extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static string|\UnitEnum|null $navigationGroup = 'Companies';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'payments';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', Transaction::class) ?? false;
    }

    /** @var array<int, array<string, mixed>>|null Each company's account, by ID, worked out once per request. */
    private ?array $accounts = null;

    public function content(Schema $schema): Schema
    {
        return $schema->components([View::make('filament.payments-summary')->viewData(fn () => $this->summary()), EmbeddedTable::make()]);
    }

    /**
     * Everything owed to us, sorted into overdue, coming up and later, plus proof waiting to be checked and what came in.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $today = Ledger::today();
        $telcos = Telco::whereHas('transactions')->with(['transactions.project', 'transactions.retainer'])->get()->keyBy('id');
        $bills = $telcos->flatMap(fn (Telco $telco) => $telco->transactions->whereNull('voided_at')->where('type', TransactionType::Charge)
            ->map(fn (Transaction $bill) => ['bill' => $bill, 'telco' => $telco, 'left' => $this->accountOf($telco)['unpaid'][$bill->id] ?? 0])
            ->filter(fn (array $row) => $row['left'] > 0))->sortBy(fn (array $row) => [$row['bill']->due_on, $row['bill']->id])->values();
        $overdue = $bills->filter(fn (array $row) => $row['bill']->due_on->lt($today))->values();
        $soon = $bills->filter(fn (array $row) => $row['bill']->due_on->gte($today) && $row['bill']->due_on->lte($today->addDays(30)))->values();
        $received = fn ($from, $to) => (int) Transaction::where('type', TransactionType::Payment)->whereNull('voided_at')
            ->whereDate('occurred_on', '>=', $from)->whereDate('occurred_on', '<=', $to)->sum('amount');
        $month = $today->startOfMonth();
        $proof = PaymentSubmission::where('status', PaymentSubmission::PENDING)->with(['telco', 'project', 'retainer'])->orderBy('created_at')->get();
        $daysLate = fn (array $row) => (int) $row['bill']->due_on->diffInDays($today);

        return [
            'today' => $today,
            'owed' => $telcos->sum(fn (Telco $t) => max(0, $this->accountOf($t)['balance'])),
            'overdue' => $overdue,
            'soon' => $soon,
            'later' => $bills->sum('left') - $overdue->sum('left') - $soon->sum('left'),
            'proof' => $proof,
            'thisMonth' => $received($month, $month->endOfMonth()),
            'lastMonth' => $received($month->subMonth(), $month->subMonth()->endOfMonth()),
            'aging' => [
                '1 to 30 days late' => $overdue->filter(fn ($r) => $daysLate($r) <= 30)->sum('left'),
                '31 to 60' => $overdue->filter(fn ($r) => $daysLate($r) > 30 && $daysLate($r) <= 60)->sum('left'),
                '61 to 90' => $overdue->filter(fn ($r) => $daysLate($r) > 60 && $daysLate($r) <= 90)->sum('left'),
                'Over 90' => $overdue->filter(fn ($r) => $daysLate($r) > 90)->sum('left'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function accountOf(Telco $telco): array
    {
        return $this->accounts[$telco->id] ??= app(Ledger::class)->account($telco);
    }

    public function table(Table $table): Table
    {
        $balance = Transaction::selectRaw("coalesce(sum(case when type in ('charge', 'refund') then amount else -amount end), 0)")->whereColumn('telco_id', 'telcos.id')->whereNull('voided_at');
        $lastPaid = Transaction::selectRaw('max(occurred_on)')->whereColumn('telco_id', 'telcos.id')->whereNull('voided_at')->where('type', TransactionType::Payment);

        return $table
            ->query(Telco::query()->select('telcos.*')->selectSub($balance, 'balance')->selectSub($lastPaid, 'last_paid_on')
                ->where(fn (Builder $q) => $q->whereHas('retainers')->orWhereHas('transactions'))->with(['retainers.payee', 'transactions']))
            ->defaultSort('balance', 'desc')
            ->recordUrl(fn (Telco $record) => TelcoResource::getUrl('view', ['record' => $record, 'relation' => 'payments']))
            ->emptyStateHeading('No payments yet')->emptyStateDescription('Open a company, then its Payments tab, to record one or set up a retainer.')
            ->columns([
                TextColumn::make('name')->label('Company')->searchable()->sortable()
                    ->description(fn (Telco $record) => $record->retainers->isEmpty() ? 'No retainer'
                        : $record->retainers->map(fn ($r) => $r->name().': '.Ledger::pesos($r->amount).' '.strtolower($r->cycle->getLabel()))->implode(' · ')),
                TextColumn::make('status')->badge()->state(fn (Telco $record) => $this->accountOf($record)['status']),
                TextColumn::make('balance')->label('Owes')->alignEnd()->sortable()->formatStateUsing(fn (int|string $state) => Ledger::pesos((int) $state)),
                TextColumn::make('overdue')->label('Overdue')->alignEnd()->color('danger')->placeholder('')
                    ->state(fn (Telco $record) => $this->accountOf($record)['overdue'] ? Ledger::pesos($this->accountOf($record)['overdue']) : null),
                TextColumn::make('next_due')->label('Next due')->placeholder('')->visibleFrom('md')
                    ->state(function (Telco $record): ?string {
                        $unpaid = $this->accountOf($record)['unpaid'];
                        $next = $record->transactions->whereNull('voided_at')->where('type', TransactionType::Charge)
                            ->filter(fn (Transaction $t) => ($unpaid[$t->id] ?? 0) > 0 && $t->due_on->gte(Ledger::today()))->sortBy('due_on')->first();

                        return $next ? $next->due_on->format('M j, Y').' · '.Ledger::pesos($unpaid[$next->id]) : null;
                    }),
                TextColumn::make('last_paid_on')->label('Last payment')->date('M j, Y')->placeholder('None')->sortable()->visibleFrom('md'),
            ]);
    }
}
