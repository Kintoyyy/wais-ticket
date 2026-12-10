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

/** The receipt for a payment we confirmed, with its PDF attached. */
class ReceiptNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Transaction $payment)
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
        $payment = $this->payment->fresh(['telco']);
        $title = config('support.billing.receipt_title') ?: 'Acknowledgement Receipt';
        $balance = app(Ledger::class)->account($payment->telco->load('transactions'))['balance'];

        return (new MailMessage)->subject("{$title} {$payment->receiptNumber()}: ".Ledger::pesos($payment->amount)." received from {$payment->telco->name}")
            ->view(['mail.notice', 'mail.notice-text'], [
                'heading' => 'Thank you for your payment',
                'body' => implode("\n", array_filter([
                    'We received '.Ledger::pesos($payment->amount).' on '.$payment->occurred_on->format('F j, Y').($payment->reference ? ", reference {$payment->reference}" : '').'.',
                    $balance > 0 ? 'You still owe '.Ledger::pesos($balance).' in all.' : 'Your account is fully paid.',
                    '',
                    "Your {$title} {$payment->receiptNumber()} is attached. You can download it again in the portal under Billing.",
                ], fn ($line) => $line !== null)),
                'url' => Filament::getPanel('portal')->getUrl().'/billing', 'button' => 'Open Billing', 'footer' => null,
            ])
            ->attachData(app(Bills::class)->receipt($payment)->output(), Bills::receiptFileName($payment), ['mime' => 'application/pdf']);
    }
}
