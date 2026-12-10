<?php

namespace App\Notifications;

use App\Models\Transaction;
use App\Services\Billing\Bills;
use App\Services\Billing\Ledger;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A bill for a company, with its PDF attached. */
class BillNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Transaction $bill, public bool $isReminder = false)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** @return array<string, string> */
    public function viaQueues(): array
    {
        return ['mail' => 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $bill = $this->bill->fresh(['telco', 'project.payee', 'retainer.payee']);
        $left = app(Ledger::class)->account($bill->telco->load('transactions'))['unpaid'][$bill->id] ?? 0;
        $payee = $bill->project?->payee ?? $bill->retainer?->payee;
        $late = $bill->due_on->lt(Ledger::today());
        $subject = ($this->isReminder ? 'Reminder: ' : '')."{$bill->billNumber()} for {$bill->telco->name}, ".Ledger::pesos($left).($late ? ' overdue' : " due {$bill->due_on->format('M j')}");

        return (new MailMessage)->subject($subject)
            ->view(['mail.notice', 'mail.notice-text'], [
                'heading' => $this->isReminder ? "{$bill->billNumber()} is past due" : "Your bill {$bill->billNumber()}",
                'body' => implode("\n", array_filter([
                    $bill->describe(),
                    Ledger::pesos($left).($late ? ' was due on ' : ' is due on ').$bill->due_on->format('F j, Y').'.',
                    '',
                    'Pay to: '.Ledger::payeeName($payee),
                    $bill->telco->billing_instructions,
                    ...array_map(fn (array $way) => $way['name'].($way['account'] ? ": {$way['account']}" : ''), Ledger::waysToPay($payee)),
                    Ledger::payeeDetails($payee),
                    '',
                    'The bill is attached, with QR codes where we have them. Once you have paid, send us the proof in the portal under Billing.',
                ], fn ($line) => $line !== null)),
                'url' => Filament::getPanel('portal')->getUrl().'/billing', 'button' => 'Open Billing', 'footer' => null,
            ])
            ->attachData(app(Bills::class)->pdf($bill)->output(), Bills::fileName($bill), ['mime' => 'application/pdf']);
    }
}
