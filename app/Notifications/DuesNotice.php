<?php

namespace App\Notifications;

use App\Models\Telco;
use App\Services\Billing\Bills;
use App\Services\Billing\Ledger;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Everything a company still owes, late and coming up, with each bill's PDF attached. */
class DuesNotice extends Notification implements ShouldQueue
{
    use Queueable;

    /** More than this and the email gets too heavy; the rest are on their Billing page. */
    public const MOST_ATTACHED = 10;

    public function __construct(public Telco $telco)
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
        $telco = $this->telco->fresh(['transactions.project.payee', 'transactions.retainer.payee']);
        $bills = app(Bills::class);
        $dues = $bills->dues($telco);
        $today = Ledger::today();
        $late = $dues->sum(fn (array $due) => $due['bill']->due_on->lt($today) ? $due['left'] : 0);
        $total = $dues->sum('left');

        $lines = $dues->map(fn (array $due) => '• '.$due['bill']->billNumber().', '.$due['bill']->describe().': '.Ledger::pesos($due['left'])
            .($due['bill']->due_on->lt($today) ? ', was due ' : ', due ').$due['bill']->due_on->format('M j, Y').' (pay '.Ledger::payeeName($due['payee']).')');

        $mail = (new MailMessage)->subject("What {$telco->name} owes: ".Ledger::pesos($total).($late ? ', '.Ledger::pesos($late).' overdue' : ''))
            ->view(['mail.notice', 'mail.notice-text'], [
                'heading' => 'Your bills with us',
                'body' => implode("\n", array_filter([
                    'You owe '.Ledger::pesos($total).($late ? ', and '.Ledger::pesos($late).' of it is overdue.' : '.'),
                    '',
                    ...$lines->all(),
                    '',
                    $telco->billing_instructions,
                    'Each bill is attached, with where to pay and QR codes. Once you have paid, send us the proof in the portal under Billing.',
                ], fn ($line) => $line !== null)),
                'url' => Filament::getPanel('portal')->getUrl().'/billing', 'button' => 'Open Billing', 'footer' => null,
            ]);

        foreach ($dues->take(self::MOST_ATTACHED) as $due) {
            $mail->attachData($bills->pdf($due['bill'])->output(), Bills::fileName($due['bill']), ['mime' => 'application/pdf']);
        }

        return $mail;
    }
}
