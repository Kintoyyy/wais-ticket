<?php

namespace App\Services\Billing;

use App\Enums\Role;
use App\Enums\TransactionType;
use App\Models\Telco;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\BillNotice;
use App\Notifications\DuesNotice;
use App\Notifications\ReceiptNotice;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/** Bills for what a company owes: one per charge, as a PDF, emailed before it is due and again when it is late. */
class Bills
{
    /** How often a late bill is sent again. */
    public const REMIND_EVERY_DAYS = 7;

    public function __construct(private Ledger $ledger) {}

    public function pdf(Transaction $bill): Document
    {
        return Pdf::loadView('reports.bill', $this->billData($bill))->setPaper('a4');
    }

    /**
     * What the bill shows.
     *
     * @return array<string, mixed>
     */
    public function billData(Transaction $bill): array
    {
        abort_unless($bill->type === TransactionType::Charge && ! $bill->voided_at, 404);
        $telco = Telco::withoutGlobalScopes()->with('transactions.project', 'transactions.retainer')->findOrFail($bill->telco_id);
        $account = $this->ledger->account($telco);
        $unpaid = $account['unpaid'];
        $payee = $bill->project?->payee ?? $bill->retainer?->payee;

        return [
            'ways' => Ledger::waysToPay($payee), 'instructions' => $telco->billing_instructions, 'from' => Ledger::issuer($payee),
            'applied' => $account['applied'][$bill->id] ?? [], 'balance' => max(0, $account['balance']),
            // Everything else they still owe, so the bill shows the whole picture.
            'others' => $telco->transactions->whereNull('voided_at')->where('type', TransactionType::Charge)
                ->filter(fn (Transaction $t) => ! $t->is($bill) && ($unpaid[$t->id] ?? 0) > 0)->sortBy([['due_on', 'asc'], ['id', 'asc']])->values(),
            'bill' => $bill, 'telco' => $telco, 'left' => $unpaid[$bill->id] ?? 0, 'unpaid' => $unpaid, 'today' => Ledger::today(),
            'issued' => $bill->billed_at ? Ledger::today()->setTimestamp($bill->billed_at->timestamp) : Ledger::today(),
            'stages' => $bill->project_id ? $bill->project->stages()->get() : null,
            'payee' => Ledger::payeeName($payee), 'details' => Ledger::payeeDetails($payee),
        ];
    }

    /** The receipt for a payment we have confirmed. */
    public function receipt(Transaction $payment): Document
    {
        return Pdf::loadView('reports.receipt', $this->receiptData($payment))->setPaper('a4');
    }

    /**
     * What the receipt shows.
     *
     * @return array<string, mixed>
     */
    public function receiptData(Transaction $payment): array
    {
        abort_unless($payment->type === TransactionType::Payment && ! $payment->voided_at, 404);
        $telco = Telco::withoutGlobalScopes()->with('transactions.project.payee', 'transactions.retainer.payee')->findOrFail($payment->telco_id);
        $account = $this->ledger->account($telco);
        $charges = $telco->transactions->keyBy('id');

        // The bills it paid, and what each still owes now.
        $lines = collect($account['applied'])->map(fn (array $parts, int $chargeId) => collect($parts)->first(fn (array $part) => $part['credit']->is($payment))
            ? ['bill' => $charges[$chargeId], 'amount' => collect($parts)->filter(fn (array $part) => $part['credit']->is($payment))->sum('amount'), 'left' => $account['unpaid'][$chargeId] ?? 0]
            : null)->filter()->values();
        $payee = $payment->project?->payee ?? $payment->retainer?->payee ?? $lines->first()['bill']?->project?->payee ?? $lines->first()['bill']?->retainer?->payee;

        return [
            'payment' => $payment, 'telco' => $telco, 'lines' => $lines, 'ahead' => $payment->amount - $lines->sum('amount'),
            'balance' => max(0, $account['balance']), 'from' => Ledger::issuer($payee), 'title' => config('support.billing.receipt_title') ?: 'Acknowledgement Receipt',
        ];
    }

    public static function receiptFileName(Transaction $payment): string
    {
        return str("{$payment->receiptNumber()} {$payment->telco->code}")->slug().'.pdf';
    }

    public static function fileName(Transaction $bill): string
    {
        return str("{$bill->billNumber()} {$bill->telco->code}")->slug().'.pdf';
    }

    /**
     * Who gets the company's bills: its managers, and its billing address if it has one.
     *
     * @return Collection<int, User|string>
     */
    public function recipients(Telco $telco): Collection
    {
        return User::where('telco_id', $telco->id)->where('role', Role::TelcoManager)->where('is_active', true)->whereNotNull('email_verified_at')->get()
            ->when(filled($telco->billing_email), fn (Collection $people) => $people->push($telco->billing_email));
    }

    /** Emails one bill now. Says whether anyone was there to get it. Only for companies we show billing to. */
    public function send(Transaction $bill, bool $isReminder = false): bool
    {
        $recipients = $this->recipients($bill->telco);

        if ($recipients->isEmpty() || ! $bill->telco->show_billing) {
            return false;
        }

        $notice = new BillNotice($bill, $isReminder);
        Notification::send($recipients->filter(fn ($r) => $r instanceof User), $notice);
        $recipients->filter(fn ($r) => is_string($r))->each(fn (string $address) => Notification::route('mail', $address)->notify($notice));
        $bill->update($isReminder ? ['company_reminded_on' => Ledger::today()] : ['billed_at' => now()]);

        return true;
    }

    /** Emails the receipt for a payment to the company. Says whether it went to anyone. */
    public function sendReceipt(Transaction $payment): bool
    {
        $recipients = $this->recipients($payment->telco);

        if ($payment->type !== TransactionType::Payment || $payment->voided_at || $recipients->isEmpty() || ! $payment->telco->show_billing) {
            return false;
        }

        $notice = new ReceiptNotice($payment);
        Notification::send($recipients->filter(fn ($r) => $r instanceof User), $notice);
        $recipients->filter(fn ($r) => is_string($r))->each(fn (string $address) => Notification::route('mail', $address)->notify($notice));
        $payment->update(['receipt_sent_at' => now()]);

        return true;
    }

    /**
     * Every bill the company still owes something on, oldest due first.
     *
     * @return Collection<int, array{bill: Transaction, left: int, payee: ?User}>
     */
    public function dues(Telco $telco): Collection
    {
        $unpaid = $this->ledger->account($telco)['unpaid'];

        return $telco->transactions->whereNull('voided_at')->where('type', TransactionType::Charge)
            ->filter(fn (Transaction $bill) => ($unpaid[$bill->id] ?? 0) > 0)->sortBy([['due_on', 'asc'], ['id', 'asc']])->values()
            ->map(fn (Transaction $bill) => ['bill' => $bill, 'left' => $unpaid[$bill->id], 'payee' => $bill->project?->payee ?? $bill->retainer?->payee]);
    }

    /** Emails everything they owe in one go, late and coming up. Says whether it went to anyone. */
    public function sendDues(Telco $telco): bool
    {
        $recipients = $this->recipients($telco);

        if ($recipients->isEmpty() || ! $telco->show_billing || $this->dues($telco->load('transactions'))->isEmpty()) {
            return false;
        }

        $notice = new DuesNotice($telco);
        Notification::send($recipients->filter(fn ($r) => $r instanceof User), $notice);
        $recipients->filter(fn ($r) => is_string($r))->each(fn (string $address) => Notification::route('mail', $address)->notify($notice));

        return true;
    }

    /**
     * Sends the bills that are due to go out today: new ones a few days before they are due, and late ones each week.
     *
     * @return array{sent: int, reminded: int}
     */
    public function sendDue(): array
    {
        $today = Ledger::today();
        $counts = ['sent' => 0, 'reminded' => 0];

        if (! config('support.billing.company_emails')) {
            return $counts;
        }

        $telcos = Telco::where('is_active', true)->where('show_billing', true)->where('email_bills', true)->whereHas('transactions', fn ($q) => $q->where('type', TransactionType::Charge)->whereNull('voided_at'))->with('transactions')->get();

        foreach ($telcos as $telco) {
            $unpaid = $this->ledger->account($telco)['unpaid'];

            foreach ($telco->transactions->whereNull('voided_at')->where('type', TransactionType::Charge) as $bill) {
                if (($unpaid[$bill->id] ?? 0) === 0) {
                    continue;
                }

                if (! $bill->billed_at && $bill->due_on->lte($today->addDays($telco->bill_days_before ?? (int) config('support.billing.days_before')))) {
                    $counts['sent'] += (int) $this->send($bill);
                } elseif ($bill->billed_at && $bill->due_on->lt($today) && (! $bill->company_reminded_on || $bill->company_reminded_on->lte($today->subDays(self::REMIND_EVERY_DAYS)))) {
                    $counts['reminded'] += (int) $this->send($bill, isReminder: true);
                }
            }
        }

        return $counts;
    }
}
