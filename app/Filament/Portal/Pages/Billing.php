<?php

namespace App\Filament\Portal\Pages;

use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Enums\TransactionType;
use App\Filament\Admin\Resources\TelcoResource;
use App\Models\PaymentSubmission;
use App\Models\Telco;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Billing\Ledger;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Notification as Notify;
use Illuminate\Validation\ValidationException;

/** What the company owes us and our team, where to pay, and the proof they sent. For their managers only. */
class Billing extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $title = 'Billing';

    protected static ?string $slug = 'billing';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.portal-billing';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user?->isTelcoManager() && $user->canUseApp() && $user->telco?->show_billing;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sendProof')->label('Send proof of payment')->icon('heroicon-m-arrow-up-tray')
                ->modalDescription('We check it against what arrived, then mark the bill paid. You will see it here.')
                ->modalSubmitActionLabel('Send')
                ->fillForm(fn () => ['paid_on' => Ledger::today()->toDateString(), 'method' => PaymentMethod::Bank->value])
                ->schema([
                    Select::make('for')->label('What is it for?')->options(fn () => Ledger::accountChoices($this->telco()))->placeholder('Anything we owe, oldest first')
                        ->helperText('Choose it if you paid someone on our team directly.'),
                    TextInput::make('amount')->prefix('₱')->numeric()->required()->minValue(0.01)->maxValue(99999999.99)->rule('decimal:0,2'),
                    DatePicker::make('paid_on')->label('Paid on')->required()->maxDate(fn () => Ledger::today()->toDateString()),
                    Select::make('method')->label('How?')->options(PaymentMethod::class)->required(),
                    TextInput::make('reference')->label('Reference number')->maxLength(100),
                    FileUpload::make('proof_path')->label('Photo or file of the proof')->required()
                        ->disk(Ledger::PROOF_DISK)->directory(Ledger::PROOF_DIR)->visibility('private')
                        ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'application/pdf'])->maxSize(10240)
                        ->automaticallyResizeImagesMode('contain')->automaticallyResizeImagesToWidth('1600')->automaticallyResizeImagesToHeight('1600')->imageResizeUpscale(false),
                    TextInput::make('note')->maxLength(255),
                ])
                ->action(function (array $data, Action $action): void {
                    $telco = $this->telco();

                    try {
                        $submission = app(Ledger::class)->submitProof($telco, $data, auth()->user());
                    } catch (ValidationException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                        $action->halt();
                    }

                    $admins = User::whereNull('telco_id')->where('is_active', true)->where('role', Role::Admin)->get();
                    Notify::send($admins, new StaffAlert(
                        "Proof of payment from {$telco->name}",
                        Ledger::pesos($submission->amount)." for {$submission->forWhat()}, paid {$submission->paid_on->format('M j')}. Check it and accept it in Billing.",
                        TelcoResource::getUrl('view', ['record' => $telco, 'relation' => 'payments'], panel: 'admin'),
                    ));

                    Notification::make()->success()->title('Sent. We will check it soon.')->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $telco = $this->telco()->load(['transactions.retainer.payee', 'transactions.project.payee', 'retainers.payee', 'projects.payee']);
        $account = app(Ledger::class)->account($telco);
        $charges = $telco->transactions->whereNull('voided_at')->where('type', TransactionType::Charge);
        $unpaid = $charges->filter(fn (Transaction $t) => ($account['unpaid'][$t->id] ?? 0) > 0)->sortBy([['due_on', 'asc'], ['id', 'asc']])->values();

        return [
            'account' => $account,
            'today' => Ledger::today(),
            'due' => $unpaid,
            'paid' => $charges->filter(fn (Transaction $t) => ($account['unpaid'][$t->id] ?? 0) === 0)->sortByDesc('due_on')->take(12)->values(),
            'payees' => $this->payees($telco),
            'instructions' => $telco->billing_instructions,
            'payments' => $telco->transactions->whereNull('voided_at')->where('type', TransactionType::Payment)->sortByDesc(fn (Transaction $t) => [$t->occurred_on, $t->id])->take(24)->values(),
            'submissions' => PaymentSubmission::where('telco_id', $telco->id)->with(['retainer.payee', 'project'])->latest()->limit(20)->get(),
        ];
    }

    /**
     * Who the company pays, and how. One entry per person or the business.
     *
     * @return list<array{name: string, details: ?string, ways: list<array{name: string, account: ?string, qr: ?string}>, for: list<string>}>
     */
    private function payees(Telco $telco): array
    {
        $items = $telco->retainers->toBase()->filter(fn ($r) => ! $r->ends_on || $r->ends_on->gte(Ledger::today()->subMonths(3)))->map(fn ($r) => [$r->payee, $r->name()])
            ->merge($telco->projects->whereNull('cancelled_at')->map(fn ($p) => [$p->payee, $p->title]));

        return $items->groupBy(fn ($item) => $item[0]?->id ?? 0)->map(fn ($group) => [
            'name' => Ledger::payeeName($group->first()[0]),
            'details' => Ledger::payeeDetails($group->first()[0]),
            'ways' => Ledger::waysToPay($group->first()[0]),
            'for' => $group->pluck(1)->all(),
        ])->values()->all();
    }

    private function telco(): Telco
    {
        return Telco::findOrFail(auth()->user()->telco_id);
    }
}
