<?php

namespace App\Filament\Admin\Pages;

use App\Enums\TransactionType;
use App\Filament\Admin\Resources\TelcoResource;
use App\Models\Telco;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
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

    public function getSubheading(): string
    {
        $accounts = Telco::whereHas('transactions')->with('transactions')->get()->map(app(Ledger::class)->account(...));
        $month = Ledger::today()->startOfMonth();
        $received = (int) Transaction::where('type', TransactionType::Payment)->whereNull('voided_at')->whereDate('occurred_on', '>=', $month)->whereDate('occurred_on', '<=', $month->endOfMonth())->sum('amount');

        return 'Owed to us: '.Ledger::pesos($accounts->sum(fn (array $a) => max(0, $a['balance'])))
            .' · Overdue: '.Ledger::pesos($accounts->sum('overdue'))
            ." · Received in {$month->format('F')}: ".Ledger::pesos($received);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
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
                TextColumn::make('status')->badge()->state(fn (Telco $record) => app(Ledger::class)->account($record)['status']),
                TextColumn::make('balance')->label('Owes')->alignEnd()->sortable()->formatStateUsing(fn (int|string $state) => Ledger::pesos((int) $state)),
                TextColumn::make('last_paid_on')->label('Last payment')->date('M j, Y')->placeholder('None')->sortable()->visibleFrom('md'),
            ]);
    }
}
