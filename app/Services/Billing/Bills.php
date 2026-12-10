<?php

namespace App\Services\Billing;

use App\Enums\Role;
use App\Enums\TransactionType;
use App\Models\Telco;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\BillNotice;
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
        abort_unless($bill->type === TransactionType::Charge && ! $bill->voided_at, 404);
        $telco = Telco::withoutGlobalScopes()->with('transactions')->findOrFail($bill->telco_id);
        $unpaid = $this->ledger->account($telco)['unpaid'];
        $payee = $bill->project?->payee ?? $bill->retainer?->payee;

        return Pdf::loadView('reports.bill', [
            'bill' => $bill, 'telco' => $telco, 'left' => $unpaid[$bill->id] ?? 0, 'unpaid' => $unpaid, 'today' => Ledger::today(),
            'issued' => $bill->billed_at ? Ledger::today()->setTimestamp($bill->billed_at->timestamp) : Ledger::today(),
            'stages' => $bill->project_id ? $bill->project->stages()->get() : null,
            'payee' => Ledger::payeeName($payee), 'details' => Ledger::payeeDetails($payee),
        ])->setPaper('a4');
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

    /** Emails one bill now. Says whether anyone was there to get it. */
    public function send(Transaction $bill, bool $isReminder = false): bool
    {
        $recipients = $this->recipients($bill->telco);

        if ($recipients->isEmpty()) {
            return false;
        }

        $notice = new BillNotice($bill, $isReminder);
        Notification::send($recipients->filter(fn ($r) => $r instanceof User), $notice);
        $recipients->filter(fn ($r) => is_string($r))->each(fn (string $address) => Notification::route('mail', $address)->notify($notice));
        $bill->update($isReminder ? ['company_reminded_on' => Ledger::today()] : ['billed_at' => now()]);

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

        $telcos = Telco::where('is_active', true)->whereHas('transactions', fn ($q) => $q->where('type', TransactionType::Charge)->whereNull('voided_at'))->with('transactions')->get();

        foreach ($telcos as $telco) {
            $unpaid = $this->ledger->account($telco)['unpaid'];

            foreach ($telco->transactions->whereNull('voided_at')->where('type', TransactionType::Charge) as $bill) {
                if (($unpaid[$bill->id] ?? 0) === 0) {
                    continue;
                }

                if (! $bill->billed_at && $bill->due_on->lte($today->addDays((int) config('support.billing.days_before')))) {
                    $counts['sent'] += (int) $this->send($bill);
                } elseif ($bill->billed_at && $bill->due_on->lt($today) && (! $bill->company_reminded_on || $bill->company_reminded_on->lte($today->subDays(self::REMIND_EVERY_DAYS)))) {
                    $counts['reminded'] += (int) $this->send($bill, isReminder: true);
                }
            }
        }

        return $counts;
    }
}
