<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Models\Project;
use App\Models\Telco;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** One-time work, such as a server setup or revamp, paid at once or in stages. Separate from retainers. */
class ProjectsRelationManager extends RelationManager
{
    protected static string $relationship = 'projects';

    protected static ?string $title = 'Projects';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-briefcase';

    /** @var ?array<int, int> */
    private ?array $unpaid = null;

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
            ->modelLabel('project')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['payee', 'stages']))
            ->defaultSort('agreed_on', 'desc')
            ->emptyStateHeading('No projects')->emptyStateDescription('Add one-time work, such as a server setup, paid at once or in stages.')
            ->columns([
                TextColumn::make('title')->wrap()->weight('medium')
                    ->description(fn (Project $record) => 'Paid to '.Ledger::payeeName($record->payee).' · agreed '.$record->agreed_on->format('M j, Y').($record->cancelled_at ? ' · cancelled' : '')),
                TextColumn::make('total')->alignEnd()->state(fn (Project $record) => Ledger::pesos($record->stages->sum('amount')))
                    ->description(fn (Project $record) => $record->stages->count().' '.str('payment')->plural($record->stages->count())),
                TextColumn::make('left')->label('Left to pay')->alignEnd()->state(fn (Project $record) => Ledger::pesos($this->left($record)))
                    ->color(fn (Project $record) => $this->overdue($record) ? 'danger' : null)
                    ->description(fn (Project $record) => $this->nextLine($record)),
            ])
            ->filters([
                TernaryFilter::make('cancelled')->label('Cancelled projects')->placeholder('Hide')->trueLabel('Only cancelled')->falseLabel('Show all')
                    ->queries(true: fn (Builder $q) => $q->whereNotNull('cancelled_at'), false: fn (Builder $q) => $q, blank: fn (Builder $q) => $q->whereNull('cancelled_at')),
            ])
            ->headerActions([$this->saveAction()->label('Add a project')->icon('heroicon-m-plus')])
            ->recordActions([
                Action::make('payments')->icon('heroicon-m-list-bullet')->color('gray')->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->modalHeading(fn (Project $record) => $record->title)
                    ->schema(fn (Project $record) => [View::make('filament.project-stages')->viewData(['project' => $record, 'unpaid' => $this->unpaid()])]),
                $this->saveAction(edit: true)->label('Edit')->icon('heroicon-m-pencil-square')->color('gray')->visible(fn (Project $record) => ! $record->cancelled_at),
                ActionGroup::make([
                    Action::make('cancel')->label('Cancel')->icon('heroicon-m-x-mark')->color('danger')->visible(fn (Project $record) => ! $record->cancelled_at)
                        ->modalHeading('Cancel this project?')->modalDescription('Payments with nothing paid on them are cancelled. What was paid stays on record.')
                        ->modalSubmitActionLabel('Cancel project')->modalCancelActionLabel('Keep it')
                        ->schema([TextInput::make('reason')->label('Why?')->required()->maxLength(200)])
                        ->action(function (array $data, Project $record): void {
                            app(Ledger::class)->cancelProject($record, $data['reason'], auth()->user());
                            $this->unpaid = null;
                            Notification::make()->success()->title('Project cancelled')->send();
                        }),
                    Action::make('delete')->label('Delete for good')->icon('heroicon-m-trash')->color('danger')
                        ->requiresConfirmation()->modalHeading('Delete this project for good?')
                        ->modalDescription('The project, all its payments and any proof sent for them are deleted, as if it never existed. For projects added by mistake or while testing. Cancel it instead to keep a record.')
                        ->modalSubmitActionLabel('Delete')
                        ->action(function (Project $record): void {
                            app(Ledger::class)->deleteProject($record, auth()->user());
                            $this->unpaid = null;
                            Notification::make()->success()->title('Project deleted')->send();
                        }),
                ]),
            ]);
    }

    private function saveAction(bool $edit = false): Action
    {
        return Action::make($edit ? 'edit' : 'add')->modalWidth('3xl')
            ->modalDescription('Each payment gets its own bill and due date, emailed to the company before it is due.')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (?Project $record) => $edit && $record ? [
                ...$record->only(['title', 'description', 'payee_id']), 'agreed_on' => $record->agreed_on->toDateString(),
                'stages' => $record->stages()->get()->map(fn (Transaction $t) => ['id' => $t->id, 'label' => $t->note, 'amount' => $t->amount / 100, 'due_on' => $t->due_on->toDateString()])->all(),
            ] : ['agreed_on' => Ledger::today()->toDateString(), 'stages' => [['label' => 'Full payment', 'due_on' => Ledger::today()->addDays(15)->toDateString()]]])
            ->schema([
                TextInput::make('title')->required()->maxLength(255)->placeholder('Server revamp and restructure'),
                Select::make('payee_id')->label('Paid to')->placeholder(config('app.name').' (the business)')->options(Ledger::payeeChoices())
                    ->helperText('Their payment details go on every bill.'),
                Textarea::make('description')->label('What the work covers')->rows(3)->maxLength(5000)->columnSpanFull()
                    ->aiGuide('The one-time work this project covers, for the company to read on their bill: what we set up or change, in a short list with one item per line, each starting with "- ".'),
                DatePicker::make('agreed_on')->label('Agreed on')->required()->maxDate(fn () => Ledger::today()->toDateString()),
                Repeater::make('stages')->label('Payments')->columnSpanFull()->columns(3)->minItems(1)->maxItems(60)->reorderable(false)
                    ->addActionLabel('Add a payment')
                    ->hint(fn (Get $get) => 'Total: '.Ledger::pesos(collect($get('stages'))->sum(fn ($s) => Ledger::centavos(is_numeric($s['amount'] ?? null) ? $s['amount'] : 0))))
                    ->hintActions([$this->splitAction()])
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('label')->label('What for')->placeholder('Downpayment')->maxLength(100)
                            ->disabled(fn (Get $get) => $this->isPaid($get('id'))),
                        TextInput::make('amount')->prefix('₱')->numeric()->required()->minValue(0.01)->maxValue(99999999.99)->rule('decimal:0,2')->live(onBlur: true)
                            ->disabled(fn (Get $get) => $this->isPaid($get('id'))),
                        DatePicker::make('due_on')->label('Due')->required()
                            ->disabled(fn (Get $get) => $this->isPaid($get('id')))
                            ->helperText(fn (Get $get) => $this->isPaid($get('id')) ? 'Has a payment on it, so it stays.' : null),
                    ]),
            ])
            ->action(function (array $data, Action $action, ?Project $record) use ($edit): void {
                // Disabled fields aren't sent, so a paid stage keeps what it has.
                $data['stages'] = collect($data['stages'] ?? [])->map(function (array $stage) use ($record): array {
                    $old = isset($stage['id']) ? $record?->stages()->find($stage['id']) : null;

                    return $old && $this->isPaid($old->id) ? ['id' => $old->id, 'label' => $old->note, 'amount' => $old->amount / 100, 'due_on' => $old->due_on->toDateString()] : $stage;
                })->values()->all();

                try {
                    app(Ledger::class)->saveProject($this->getOwnerRecord(), $data, auth()->user(), $edit ? $record : null);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();
                }

                $this->unpaid = null;
                Notification::make()->success()->title('Project saved')->send();
            });
    }

    /** Fills the payments in: a total split equally, some months apart. */
    private function splitAction(): Action
    {
        return Action::make('split')->label('Split equally')->icon('heroicon-m-calculator')
            ->modalHeading('Split into equal payments')->modalSubmitActionLabel('Fill in the payments')->modalWidth('md')
            ->schema([
                TextInput::make('total')->prefix('₱')->numeric()->required()->minValue(0.01)->maxValue(99999999.99),
                TextInput::make('count')->label('How many payments?')->integer()->required()->minValue(1)->maxValue(60)->default(3),
                DatePicker::make('first_due')->label('First one due')->required()->default(fn () => Ledger::today()->toDateString()),
                TextInput::make('months_apart')->label('Months apart')->integer()->required()->minValue(1)->maxValue(12)->default(1),
            ])
            ->action(function (array $data, Get $get, Set $set): void {
                // Paid ones stay; the split replaces the rest.
                $paid = collect($get('stages'))->filter(fn ($stage) => $this->isPaid($stage['id'] ?? null))->values();
                $set('stages', [...$paid->all(), ...Ledger::equalStages($data['total'], (int) $data['count'], $data['first_due'], (int) $data['months_apart'])]);
            });
    }

    private function isPaid(mixed $stageId): bool
    {
        return filled($stageId) && isset($this->unpaid()[(int) $stageId]) && $this->unpaid()[(int) $stageId] < (Transaction::find($stageId)?->amount ?? 0);
    }

    /** @return array<int, int> */
    private function unpaid(): array
    {
        return $this->unpaid ??= app(Ledger::class)->account(Telco::with('transactions')->findOrFail($this->getOwnerRecord()->getKey()))['unpaid'];
    }

    private function left(Project $project): int
    {
        return $project->stages->sum(fn (Transaction $t) => $this->unpaid()[$t->id] ?? 0);
    }

    private function overdue(Project $project): bool
    {
        return $project->stages->contains(fn (Transaction $t) => ($this->unpaid()[$t->id] ?? 0) > 0 && $t->due_on->lt(Ledger::today()));
    }

    private function nextLine(Project $project): ?string
    {
        $next = $project->stages->first(fn (Transaction $t) => ($this->unpaid()[$t->id] ?? 0) > 0);

        return match (true) {
            $project->stages->isEmpty() => null,
            $next === null => 'Fully paid',
            default => 'Next: '.Ledger::pesos($this->unpaid()[$next->id]).($next->due_on->lt(Ledger::today()) ? ', was due ' : ', due ').$next->due_on->format('M j, Y'),
        };
    }
}
