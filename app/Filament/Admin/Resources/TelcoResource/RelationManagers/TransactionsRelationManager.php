<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Enums\BillingCycle;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Filament\Support\Improve;
use App\Models\Retainer;
use App\Models\Telco;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use App\Services\Reports\MonthlyReports;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class TransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transactions';

    protected static ?string $title = 'Payments';

    /** @var ?array{balance: int, overdue: int, status: PaymentStatus, unpaid: array<int, int>} */
    private ?array $account = null;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('viewAny', Transaction::class) ?? false;
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('entry')
            ->stackedOnMobile()
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['createdBy', 'voidedBy']))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('occurred_on')->orderByDesc('id'))
            ->heading(fn () => $this->balanceLine())
            ->description(fn () => $this->retainerLine())
            ->emptyStateHeading('No payments yet')->emptyStateDescription('Record a payment, or set up a retainer to add charges automatically.')
            ->columns([
                TextColumn::make('occurred_on')->label('Date')->date('M j, Y')->sortable(),
                TextColumn::make('type')->badge()
                    ->formatStateUsing(fn (Transaction $record) => $record->voided_at ? "{$record->type->getLabel()}, cancelled" : $record->type->getLabel())
                    ->color(fn (Transaction $record) => $record->voided_at ? 'gray' : $record->type->getColor()),
                TextColumn::make('amount')->alignEnd()->formatStateUsing(fn (Transaction $record) => Ledger::pesos($record->signedAmount()))
                    ->extraAttributes(fn (Transaction $record) => $record->voided_at ? ['style' => 'text-decoration:line-through;opacity:.6'] : [])
                    ->description(fn (Transaction $record) => $this->stateOf($record)),
                TextColumn::make('details')->wrap()->searchable(['reference', 'note'])->placeholder('')
                    ->state(fn (Transaction $record) => collect([$record->note, $record->period(), $record->method?->getLabel(), $record->reference ? "Ref. {$record->reference}" : null])->filter()->implode(' · '))
                    ->description(fn (Transaction $record) => $record->voided_at
                        ? "Cancelled by {$record->voidedBy?->name}: {$record->void_reason}"
                        : 'Recorded '.($record->createdBy ? "by {$record->createdBy->name}" : 'automatically')),
            ])
            ->filters([
                SelectFilter::make('type')->options(TransactionType::class),
                TernaryFilter::make('voided')->label('Cancelled entries')->placeholder('Show')->trueLabel('Only cancelled')->falseLabel('Hide')
                    ->queries(true: fn (Builder $q) => $q->whereNotNull('voided_at'), false: fn (Builder $q) => $q->whereNull('voided_at')),
            ])
            ->headerActions([
                $this->entryAction(TransactionType::Payment)->label('Record a payment')->icon('heroicon-m-plus'),
                $this->retainerAction(),
                ActionGroup::make([
                    $this->entryAction(TransactionType::Charge)->label('Add a charge')->icon('heroicon-m-document-plus')->modalDescription('For one-off work, or an old balance. The retainer adds its own charges.'),
                    $this->entryAction(TransactionType::Discount)->label('Add a discount or correction')->icon('heroicon-m-receipt-percent')->modalDescription('Lowers what they owe, without a payment.'),
                    $this->entryAction(TransactionType::Refund)->label('Record a refund')->icon('heroicon-m-arrow-uturn-left')->modalDescription('Money you have already given back to them.'),
                    $this->statementAction(),
                ]),
            ])
            ->recordActions([
                Action::make('proof')->icon('heroicon-m-photo')->color('gray')->visible(fn (Transaction $record) => $record->proof_path !== null)
                    ->url(fn (Transaction $record) => route('payments.proof', $record), shouldOpenInNewTab: true)
                    ->extraAttributes(fn (Transaction $record) => ['data-preview' => str_ends_with(strtolower((string) $record->proof_path), '.pdf') ? 'pdf' : 'image', 'data-name' => 'Payment proof']),
                Action::make('void')->label('Cancel')->icon('heroicon-m-x-mark')->color('danger')
                    ->visible(fn (Transaction $record) => auth()->user()->can('update', $record))
                    ->modalHeading('Cancel this entry')->modalDescription('It stays in the list but no longer counts. This cannot be undone.')
                    ->modalSubmitActionLabel('Cancel entry')->modalCancelActionLabel('Keep it')
                    ->schema([TextInput::make('reason')->hintActions(Improve::actions())->label('Why?')->required()->maxLength(255)])
                    ->action(function (array $data, Transaction $record): void {
                        app(Ledger::class)->void($record, $data['reason'], auth()->user());
                        $this->done('Entry cancelled');
                    }),
            ]);
    }

    private function entryAction(TransactionType $type): Action
    {
        $isPayment = $type === TransactionType::Payment;
        $isCharge = $type === TransactionType::Charge;
        $today = fn () => Ledger::today()->toDateString();

        return Action::make($type->value)->modalSubmitActionLabel('Save')
            ->schema([
                self::amountField(),
                DatePicker::make('occurred_on')->label('Date')->required()->default($today)->maxDate($today),
                DatePicker::make('due_on')->label('Due')->required()->default($today)->visible($isCharge),
                Select::make('method')->options(PaymentMethod::class)->required()->visible($isPayment || $type === TransactionType::Refund),
                TextInput::make('reference')->label('Reference or OR number')->maxLength(100)->visible(! ($type === TransactionType::Discount)),
                DatePicker::make('period_start')->label('Covers from')->requiredWith('period_end')->visible($isPayment || $isCharge),
                DatePicker::make('period_end')->label('Covers to')->requiredWith('period_start')->afterOrEqual('period_start')->visible($isPayment || $isCharge),
                FileUpload::make('proof_path')->label('Photo or file of the proof')->disk(Ledger::PROOF_DISK)->directory(Ledger::PROOF_DIR)->visibility('private')
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'application/pdf'])->maxSize(10240)
                    ->automaticallyResizeImagesMode('contain')->automaticallyResizeImagesToWidth('1600')->automaticallyResizeImagesToHeight('1600')->imageResizeUpscale(false),
                TextInput::make('note')->hintActions(Improve::actions())->label($isCharge ? 'What for?' : 'Note')->maxLength(255)->required(! $isPayment),
            ])
            ->action(fn (array $data, Action $action) => $this->attempt($action, 'Saved', fn () => app(Ledger::class)->record($this->getOwnerRecord(), $type, $data, auth()->user())));
    }

    private function retainerAction(): Action
    {
        return Action::make('retainer')->icon('heroicon-m-arrow-path')->color('gray')
            ->label(fn () => $this->retainer() ? 'Edit retainer' : 'Set up retainer')
            ->modalDescription('What they pay us regularly. Each period adds a charge; you record the payment when it arrives.')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn () => ($retainer = $this->retainer())
                ? [...$retainer->only(['due_day', 'included_hours', 'notes']), 'amount' => $retainer->amount / 100, 'cycle' => $retainer->cycle->value, 'starts_on' => $retainer->starts_on->toDateString(), 'ends_on' => $retainer->ends_on?->toDateString()]
                : ['cycle' => BillingCycle::Monthly->value, 'due_day' => 5, 'starts_on' => Ledger::today()->startOfMonth()->toDateString()])
            ->schema([
                self::amountField()->live(onBlur: true)->helperText('A new amount applies from the next charge.'),
                Select::make('cycle')->label('How often?')->options(BillingCycle::class)->required()->live(),
                DatePicker::make('starts_on')->label('First period starts')->required()->live(onBlur: true),
                TextInput::make('due_day')->label('Due on which day of the month?')->integer()->minValue(1)->maxValue(31)->required()->live(onBlur: true),
                DatePicker::make('ends_on')->label('Ends')->afterOrEqual('starts_on')->live(onBlur: true)->helperText('Set this to stop new charges.'),
                TextInput::make('included_hours')->label('Support hours included each period')->integer()->minValue(1)->maxValue(10000)->helperText('Optional. Compared with the time your staff log.'),
                Textarea::make('notes')->rows(2)->maxLength(2000)
                    ->aiGuide('Our own notes on this billing plan, such as what was agreed and with whom. One or two sentences.'),
                TextEntry::make('preview')->hiddenLabel()->state(fn (Get $get) => $this->preview($get)),
            ])
            ->action(fn (array $data, Action $action) => $this->attempt($action, 'Retainer saved', fn () => app(Ledger::class)->saveRetainer($this->getOwnerRecord(), $data, auth()->user())));
    }

    private function statementAction(): Action
    {
        return Action::make('statement')->label('Download a statement')->icon('heroicon-m-document-arrow-down')->modalSubmitActionLabel('Download PDF')
            ->schema([
                DatePicker::make('from')->required()->default(fn () => Ledger::today()->startOfYear()->toDateString()),
                DatePicker::make('until')->label('To')->required()->default(fn () => Ledger::today()->toDateString())->afterOrEqual('from'),
            ])
            ->action(fn (array $data) => $this->redirect(route('statements.pdf', ['telco' => $this->getOwnerRecord(), 'from' => Carbon::parse($data['from'])->toDateString(), 'until' => Carbon::parse($data['until'])->toDateString()])));
    }

    private static function amountField(): TextInput
    {
        return TextInput::make('amount')->prefix('₱')->numeric()->required()->minValue(0.01)->maxValue(99999999.99)->rule('decimal:0,2');
    }

    /** Says what saving will charge, so a wrong start date is caught first. */
    private function preview(Get $get): string
    {
        if (blank($get('starts_on')) || blank($get('cycle')) || ! is_numeric($get('amount')) || ! in_array((int) $get('due_day'), range(1, 31), true)) {
            return '';
        }

        $ledger = app(Ledger::class);
        $retainer = $ledger->fillRetainer($this->retainer() ?? new Retainer, array_map($get, array_combine($keys = ['amount', 'cycle', 'due_day', 'starts_on', 'ends_on'], $keys)));

        if ($retainer->starts_on->lt(Ledger::today()->subMonths(12)) && $retainer->isDirty('starts_on')) {
            return '';
        }

        $periods = $ledger->uncharged($retainer);
        $count = count($periods);

        return $count === 0 ? 'Saving adds no charge now.' : 'Saving adds '.$count.' '.str('charge')->plural($count).' now, '.Ledger::pesos($count * $retainer->amount).' in total.';
    }

    private function balanceLine(): string
    {
        ['balance' => $balance, 'overdue' => $overdue, 'status' => $status] = $this->account();

        return match (true) {
            $balance < 0 => 'Paid in advance: '.Ledger::pesos(-$balance),
            $balance > 0 => 'They owe '.Ledger::pesos($balance).($overdue > 0 ? ', '.Ledger::pesos($overdue).' of it overdue' : ''),
            default => $status->getLabel(),
        };
    }

    private function retainerLine(): string
    {
        $retainer = $this->retainer();

        if (! $retainer) {
            return 'No retainer.';
        }

        $used = $retainer->included_hours ? app(Ledger::class)->minutesUsed($retainer) : null;

        return collect([
            "Retainer: {$this->describe($retainer)}",
            $retainer->ends_on ? ($retainer->ends_on->lt(Ledger::today()) ? 'Ended ' : 'Ends ').$retainer->ends_on->format('M j, Y') : null,
            $used === null ? null : 'Support time this period: '.MonthlyReports::duration($used)." of {$retainer->included_hours} h",
            $retainer->notes,
        ])->filter()->implode(' · ');
    }

    private function describe(Retainer $retainer): string
    {
        return Ledger::pesos($retainer->amount).' '.strtolower($retainer->cycle->getLabel());
    }

    private function stateOf(Transaction $record): ?string
    {
        $left = $this->account()['unpaid'][$record->id] ?? null;

        return match (true) {
            $left === null => null,
            $left === 0 => 'Paid',
            default => ($left < $record->amount ? Ledger::pesos($left).' left, ' : '').($record->due_on->lt(Ledger::today()) ? 'was due ' : 'due ').$record->due_on->format('M j'),
        };
    }

    /** @return array{balance: int, overdue: int, status: PaymentStatus, unpaid: array<int, int>} */
    private function account(): array
    {
        return $this->account ??= app(Ledger::class)->account(Telco::with('transactions')->findOrFail($this->getOwnerRecord()->getKey()));
    }

    private function retainer(): ?Retainer
    {
        return $this->getOwnerRecord()->retainer()->first();
    }

    private function attempt(Action $action, string $success, \Closure $work): void
    {
        try {
            $work();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
            $action->halt();
        }

        $this->done($success);
    }

    private function done(string $message): void
    {
        $this->account = null;
        Notification::make()->success()->title($message)->send();
    }
}
