<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Enums\BillingCycle;
use App\Models\Retainer;
use App\Models\Telco;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use App\Services\Reports\MonthlyReports;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** What the company pays regularly. Each retainer goes to one of our team, or to the business. */
class RetainersRelationManager extends RelationManager
{
    protected static string $relationship = 'retainers';

    protected static ?string $title = 'Retainers';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-arrow-path';

    /** @var ?array<string, array{balance: int, overdue: int}> */
    private ?array $accounts = null;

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
            ->modelLabel('retainer')
            ->modifyQueryUsing(fn ($query) => $query->with('payee'))
            ->emptyStateHeading('No retainer')->emptyStateDescription('Add one for each person or agreement the company pays regularly.')
            ->columns([
                TextColumn::make('name')->label('Retainer')->state(fn (Retainer $record) => $record->name())
                    ->description(fn (Retainer $record) => 'Paid to '.Ledger::payeeName($record->payee).($record->split ? ', shared: '.$this->shares($record) : '')),
                TextColumn::make('amount')->alignEnd()->formatStateUsing(fn (Retainer $record) => Ledger::pesos($record->amount).' '.strtolower($record->cycle->getLabel()))
                    ->description(fn (Retainer $record) => "Due on day {$record->due_day}"),
                TextColumn::make('owed')->label('Owed now')->alignEnd()->state(fn (Retainer $record) => $this->owed($record))
                    ->description(fn (Retainer $record) => $this->overdueLine($record))->color(fn (Retainer $record) => $this->overdueLine($record) ? 'danger' : null),
                TextColumn::make('starts_on')->label('Runs')->state(fn (Retainer $record) => $record->starts_on->format('M j, Y').' to '.($record->ends_on?->format('M j, Y') ?? 'no end'))
                    ->description(fn (Retainer $record) => $this->hoursLine($record)),
            ])
            ->headerActions([$this->saveAction()->label('Add a retainer')->icon('heroicon-m-plus')])
            ->recordActions([
                $this->saveAction(edit: true)->label('Edit')->icon('heroicon-m-pencil-square')->color('gray'),
                ActionGroup::make([
                    Action::make('delete')->label('Delete for good')->icon('heroicon-m-trash')->color('danger')
                        ->requiresConfirmation()->modalHeading('Delete this retainer for good?')
                        ->modalDescription('The retainer, all its charges, the payments made for it and any proof sent are deleted. For retainers added by mistake or while testing. To stop it, set an end date instead.')
                        ->modalSubmitActionLabel('Delete')
                        ->action(function (Retainer $record): void {
                            app(Ledger::class)->deleteRetainer($record, auth()->user());
                            $this->accounts = null;
                            Notification::make()->success()->title('Retainer deleted')->send();
                        }),
                ]),
            ]);
    }

    private function saveAction(bool $edit = false): Action
    {
        return Action::make($edit ? 'edit' : 'add')
            ->modalDescription('Each period adds a charge, and its bill goes to the company. You record the payment when it arrives, or accept the proof they send.')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (?Retainer $record) => $edit && $record
                ? [...$record->only(['title', 'payee_id', 'due_day', 'included_hours', 'notes', 'split']), 'amount' => $record->amount / 100, 'cycle' => $record->cycle->value,
                    'starts_on' => $record->starts_on->toDateString(), 'ends_on' => $record->ends_on?->toDateString()]
                : ['cycle' => BillingCycle::Monthly->value, 'due_day' => 5, 'starts_on' => Ledger::today()->startOfMonth()->toDateString()])
            ->schema(fn (?Retainer $record) => [
                TextInput::make('title')->label('Name')->maxLength(255)->placeholder('Monthly server support')->helperText('Optional. Shown on bills.'),
                Select::make('payee_id')->label('Paid to')->placeholder(config('app.name').' (the business)')->options(Ledger::payeeChoices())->live()
                    ->helperText('The company pays them directly. Their payment details on their profile go on the bill.'),
                Repeater::make('split')->label('How we share it')->visible(fn (Get $get) => blank($get('payee_id')))->defaultItems(0)->columns(2)
                    ->addActionLabel('Add a share')->helperText('Optional, and only our team sees it.')
                    ->schema([
                        Select::make('user_id')->label('Who')->options(Ledger::payeeChoices())->required()->distinct(),
                        TextInput::make('percent')->label('Share')->numeric()->minValue(0.01)->maxValue(100)->suffix('%')->required(),
                    ]),
                TextInput::make('amount')->prefix('₱')->numeric()->required()->minValue(0.01)->maxValue(99999999.99)->rule('decimal:0,2')->live(onBlur: true)
                    ->helperText($edit ? 'A new amount applies from the next charge.' : null),
                Select::make('cycle')->label('How often?')->options(BillingCycle::class)->required()->live(),
                DatePicker::make('starts_on')->label('First period starts')->required()->live(onBlur: true),
                TextInput::make('due_day')->label('Due on which day of the month?')->integer()->minValue(1)->maxValue(31)->required()->live(onBlur: true),
                DatePicker::make('ends_on')->label('Ends')->afterOrEqual('starts_on')->live(onBlur: true)->helperText('Set this to stop new charges.'),
                TextInput::make('included_hours')->label('Support hours included each period')->integer()->minValue(1)->maxValue(10000)->helperText('Optional. Compared with the time your staff log.'),
                Textarea::make('notes')->rows(2)->maxLength(2000)
                    ->aiGuide('Our own notes on this billing plan, such as what was agreed and with whom. One or two sentences.'),
                TextEntry::make('preview')->hiddenLabel()->state(fn (Get $get) => $this->preview($get, $record)),
            ])
            ->action(function (array $data, Action $action, ?Retainer $record) use ($edit): void {
                try {
                    app(Ledger::class)->saveRetainer($this->getOwnerRecord(), $data, auth()->user(), $edit ? $record : null);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();
                }

                $this->accounts = null;
                Notification::make()->success()->title('Retainer saved')->send();
            });
    }

    /** Says what saving will charge, so a wrong start date is caught first. */
    private function preview(Get $get, ?Retainer $record): string
    {
        if (blank($get('starts_on')) || blank($get('cycle')) || ! is_numeric($get('amount')) || ! in_array((int) $get('due_day'), range(1, 31), true)) {
            return '';
        }

        $ledger = app(Ledger::class);
        $retainer = $ledger->fillRetainer($record ? clone $record : new Retainer, array_map($get, array_combine($keys = ['amount', 'cycle', 'due_day', 'starts_on', 'ends_on'], $keys)));

        if ($retainer->starts_on->lt(Ledger::today()->subMonths(12)) && $retainer->isDirty('starts_on')) {
            return '';
        }

        $count = count($ledger->uncharged($retainer));

        return $count === 0 ? 'Saving adds no charge now.' : 'Saving adds '.$count.' '.str('charge')->plural($count).' now, '.Ledger::pesos($count * $retainer->amount).' in total.';
    }

    private function owed(Retainer $retainer): string
    {
        $this->accounts ??= app(Ledger::class)->account(Telco::with('transactions')->findOrFail($this->getOwnerRecord()->getKey()))['accounts'];
        $account = $this->accounts["retainer:{$retainer->id}"] ?? ['balance' => 0, 'overdue' => 0];

        return match (true) {
            $account['balance'] < 0 => Ledger::pesos(-$account['balance']).' paid ahead',
            $account['balance'] === 0 => 'Nothing',
            default => Ledger::pesos($account['balance']),
        };
    }

    private function overdueLine(Retainer $retainer): ?string
    {
        $this->owed($retainer);
        $overdue = $this->accounts["retainer:{$retainer->id}"]['overdue'] ?? 0;

        return $overdue ? Ledger::pesos($overdue).' overdue' : null;
    }

    private function shares(Retainer $retainer): string
    {
        $names = Ledger::payeeChoices();

        return collect($retainer->split)->map(fn (array $share) => ($names[$share['user_id']] ?? 'someone').' '.rtrim(rtrim(number_format($share['percent'], 2), '0'), '.').'%')->implode(', ');
    }

    private function hoursLine(Retainer $retainer): ?string
    {
        $used = $retainer->included_hours ? app(Ledger::class)->minutesUsed($retainer) : null;

        return $used === null ? $retainer->notes : 'Support time this period: '.MonthlyReports::duration($used)." of {$retainer->included_hours} h";
    }
}
