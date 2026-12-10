<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TransactionType;
use App\Filament\Admin\Resources\TelcoResource;
use App\Filament\Support\Improve;
use App\Models\Project;
use App\Models\Retainer;
use App\Models\Telco;
use App\Models\Transaction;
use App\Services\Billing\Bills;
use App\Services\Billing\Ledger;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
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

    /** @var ?array{balance: int, overdue: int, status: PaymentStatus, unpaid: array<int, int>, accounts: array<string, array{balance: int, overdue: int}>} */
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
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['createdBy', 'voidedBy', 'retainer.payee', 'project']))
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('occurred_on')->orderByDesc('id'))
            ->heading(fn () => $this->balanceLine())
            ->description(fn () => $this->accountsLine())
            ->emptyStateHeading('No payments yet')->emptyStateDescription('Record a payment, add a project, or set up a retainer to add charges automatically.')
            ->columns([
                TextColumn::make('occurred_on')->label('Date')->date('M j, Y')->sortable(),
                TextColumn::make('type')->badge()
                    ->formatStateUsing(fn (Transaction $record) => $record->voided_at ? "{$record->type->getLabel()}, cancelled" : $record->type->getLabel())
                    ->color(fn (Transaction $record) => $record->voided_at ? 'gray' : $record->type->getColor()),
                TextColumn::make('amount')->alignEnd()->formatStateUsing(fn (Transaction $record) => Ledger::pesos($record->signedAmount()))
                    ->extraAttributes(fn (Transaction $record) => $record->voided_at ? ['style' => 'text-decoration:line-through;opacity:.6'] : [])
                    ->description(fn (Transaction $record) => $this->stateOf($record)),
                TextColumn::make('details')->wrap()->searchable(['reference', 'note'])->placeholder('')
                    ->state(fn (Transaction $record) => collect([
                        $record->project?->title ?? $record->retainer?->name(),
                        $record->retainer_id && $record->note === $record->retainer?->name() ? null : $record->note,
                        $record->period(), $record->method?->getLabel(), $record->reference ? "Ref. {$record->reference}" : null,
                    ])->filter()->implode(' · '))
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
                Action::make('emailDues')->label('Email what they owe')->icon('heroicon-m-envelope')->color('gray')
                    ->visible(fn () => $this->getOwnerRecord()->show_billing && $this->account()['balance'] > 0)
                    ->requiresConfirmation()->modalHeading('Email them what they owe?')
                    ->modalDescription(fn () => 'One email listing every unpaid bill, late and coming up, with each PDF attached. It goes to '
                        .(app(Bills::class)->recipients($this->getOwnerRecord())->map(fn ($r) => is_string($r) ? $r : $r->email)->implode(', ') ?: 'nobody yet: they have no manager with a confirmed email, and no billing email').'.')
                    ->modalSubmitActionLabel('Send')
                    ->action(fn () => app(Bills::class)->sendDues($this->getOwnerRecord())
                        ? $this->done('Sent')
                        : Notification::make()->warning()->title('Nobody to send it to')->body('Add a billing email on the company, or invite a manager.')->send()),
                ActionGroup::make([
                    $this->entryAction(TransactionType::Charge)->label('Add a charge')->icon('heroicon-m-document-plus')->modalDescription('For a small one-off, or an old balance. Retainers add their own charges, and projects have their payments.'),
                    $this->entryAction(TransactionType::Discount)->label('Add a discount or correction')->icon('heroicon-m-receipt-percent')->modalDescription('Lowers what they owe, without a payment.'),
                    $this->entryAction(TransactionType::Refund)->label('Record a refund')->icon('heroicon-m-arrow-uturn-left')->modalDescription('Money you have already given back to them.'),
                    $this->statementAction(),
                    Action::make('deleteAll')->label('Delete all billing')->icon('heroicon-m-trash')->color('danger')
                        ->visible(fn () => auth()->user()->can('create', Transaction::class))
                        ->modalHeading('Delete all billing for this company?')
                        ->modalDescription('Every charge, payment, project, retainer and proof of payment is deleted for good, as if billing never started. Use it to clear out testing. To undo one mistake, cancel that entry instead.')
                        ->modalSubmitActionLabel('Delete everything')
                        ->schema([TextInput::make('confirm')->label(fn () => "Type {$this->getOwnerRecord()->code} to confirm")->required()
                            ->in(fn () => [$this->getOwnerRecord()->code])->validationMessages(['in' => 'That is not the company\'s short code.'])])
                        ->action(function (): void {
                            app(Ledger::class)->deleteAllBilling($this->getOwnerRecord(), auth()->user());
                            Notification::make()->success()->title('All billing deleted')->send();
                            $this->redirect(TelcoResource::getUrl('view', ['record' => $this->getOwnerRecord(), 'relation' => 'payments']));
                        }),
                ]),
            ])
            ->recordActions([
                Action::make('bill')->icon('heroicon-m-document-text')->color('gray')
                    ->visible(fn (Transaction $record) => $record->type === TransactionType::Charge && ! $record->voided_at)
                    ->url(fn (Transaction $record) => route('bills.pdf', $record), shouldOpenInNewTab: true),
                Action::make('emailBill')->label(fn (Transaction $record) => $record->billed_at ? 'Email again' : 'Email bill')->icon('heroicon-m-envelope')->color('gray')
                    ->visible(fn (Transaction $record) => $this->getOwnerRecord()->show_billing && $record->type === TransactionType::Charge && ! $record->voided_at && ($this->account()['unpaid'][$record->id] ?? 0) > 0)
                    ->requiresConfirmation()->modalHeading('Email this bill?')
                    ->modalDescription(fn (Transaction $record) => 'It goes to '.(app(Bills::class)->recipients($this->getOwnerRecord())->map(fn ($r) => is_string($r) ? $r : $r->email)->implode(', ') ?: 'nobody yet: they have no manager with a confirmed email, and no billing email').', with the PDF.')
                    ->action(function (Transaction $record): void {
                        app(Bills::class)->send($record, isReminder: $record->billed_at !== null && $record->due_on->lt(Ledger::today()))
                            ? $this->done('Bill sent')
                            : Notification::make()->warning()->title('Nobody to send it to')->body('Add a billing email on the company, or invite a manager.')->send();
                    }),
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
                Action::make('delete')->iconButton()->icon('heroicon-m-trash')->color('danger')->tooltip('Delete for good')
                    ->visible(fn () => auth()->user()->can('create', Transaction::class))
                    ->requiresConfirmation()->modalHeading('Delete this entry for good?')
                    ->modalDescription('It disappears from the list, the balance and every statement, with any proof sent for it. For entries made by mistake or while testing. Cancel it instead to keep a record.')
                    ->modalSubmitActionLabel('Delete')
                    ->action(function (Transaction $record): void {
                        app(Ledger::class)->deleteEntry($record, auth()->user());
                        $this->done('Entry deleted');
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
                Select::make('for')->label('For')->placeholder('Anything owed, oldest first')
                    ->options(fn () => Ledger::accountChoices($this->getOwnerRecord(), withOther: false))->visible(! $isCharge)
                    ->helperText('A retainer or project paid to one of our team should name it, so it only counts there.'),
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

    private function balanceLine(): string
    {
        ['balance' => $balance, 'overdue' => $overdue, 'status' => $status] = $this->account();

        return match (true) {
            $balance < 0 => 'Paid in advance: '.Ledger::pesos(-$balance),
            $balance > 0 => 'They owe '.Ledger::pesos($balance).($overdue > 0 ? ', '.Ledger::pesos($overdue).' of it overdue' : ''),
            default => $status->getLabel(),
        };
    }

    /** What each retainer and project still needs, so the one line above the list says it all. */
    private function accountsLine(): string
    {
        $accounts = $this->account()['accounts'];
        $telco = $this->getOwnerRecord();
        $lines = $telco->retainers()->with('payee')->get()->toBase()->map(fn (Retainer $r) => "{$r->name()}: ".$this->owing($accounts["retainer:{$r->id}"] ?? null))
            ->merge($telco->projects()->whereNull('cancelled_at')->get()->map(fn (Project $p) => "{$p->title}: ".$this->owing($accounts["project:{$p->id}"] ?? null)));

        return $lines->isEmpty() ? 'No retainer or project.' : $lines->implode(' · ');
    }

    /** @param  ?array{balance: int, overdue: int}  $account */
    private function owing(?array $account): string
    {
        return match (true) {
            $account === null || $account['balance'] === 0 => 'nothing owed',
            $account['balance'] < 0 => Ledger::pesos(-$account['balance']).' paid ahead',
            default => Ledger::pesos($account['balance']).' owed'.($account['overdue'] > 0 ? ', '.Ledger::pesos($account['overdue']).' overdue' : ''),
        };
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
