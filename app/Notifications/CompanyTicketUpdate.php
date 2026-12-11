<?php

namespace App\Notifications;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\Mail\InboundMail;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/** Keeps a company's staff up to date on their ticket, in the portal and by email. Replying to the email adds to the ticket. */
class CompanyTicketUpdate extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(public Ticket $ticket, public string $what, public ?TicketMessage $message = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        // Checked again here, because a queued message may since have been made internal, unsent, or the person moved.
        $allowed = $notifiable->is_active
            && $notifiable->telco_id === $this->ticket->telco_id
            && ! $this->message?->is_internal
            && ! $this->message?->isUnsent();

        return match (true) {
            ! $allowed => [],
            // They just sent it, so there is nothing new for them in the portal.
            $this->what === 'received' => config('support.email_companies') ? ['mail'] : [],
            config('support.email_companies') => ['mail', 'database'],
            default => ['database'],
        };
    }

    /** Kept apart from slower work, so people hear straight away. @return array<string, string> */
    public function viaQueues(): array
    {
        return ['database' => 'alerts', 'mail' => 'mail'];
    }

    public function toDatabase(object $notifiable): array
    {
        $title = match ($this->what) {
            'opened' => "We opened a ticket for you: {$this->ticket->number}",
            'resolved' => "Marked as fixed: {$this->ticket->number}",
            'closed' => "Closed: {$this->ticket->number}",
            'mentioned' => ($this->message?->user?->name ?? config('app.name'))." mentioned you on {$this->ticket->number}",
            default => 'New reply from '.($this->message?->user?->name ?? config('app.name')),
        };

        return PanelNotification::make()
            ->title(e($title))
            ->body(e(in_array($this->what, ['replied', 'mentioned'], true) && $this->message ? str($this->message->body)->squish()->limit(140) : $this->ticket->subject))
            ->color('info')
            ->actions([Action::make('view')->label('Open ticket')->url(url("/portal/tickets/{$this->ticket->id}"))->markAsRead()])
            ->getDatabaseMessage();
    }

    public function toMail(object $notifiable): MailMessage
    {
        // An address nobody has confirmed might be a stranger's, so it only learns that something happened.
        $private = $notifiable->email_verified_at === null;
        $heading = match ($this->what) {
            'received' => "We got your message. Your ticket number is {$this->ticket->number}.",
            'opened' => "We opened ticket {$this->ticket->number} for you",
            'resolved' => "{$this->ticket->number} is marked as fixed",
            'closed' => "{$this->ticket->number} is closed",
            'mentioned' => "You were mentioned on {$this->ticket->number}",
            default => "New reply on {$this->ticket->number}",
        };
        $again = InboundMail::isOn() ? 'reply to this email' : 'open the ticket and reply there';
        $body = match ($this->what) {
            'received' => "We'll reply here as soon as we can.",
            'opened' => "{$this->ticket->subject}\n\nWe'll let you know how it goes.",
            'resolved' => "If it still isn't working, {$again}. That opens it again.",
            'closed' => "{$this->ticket->subject}\nReason: {$this->ticket->close_reason?->getLabel()}\n\nIf you still need help, {$again}. That opens it again.",
            default => "{$this->message?->body}\n\n".($this->message?->user?->isStaff() ? $this->message->user->signature() : '— '.($this->message?->user?->name ?? config('app.name'))),
        };
        $host = str(config('support.email'))->after('@')->value() ?: 'localhost';

        $mail = new MailMessage;
        $author = $this->message?->user;

        // Sent from the support address, under the name of whoever wrote it.
        if (in_array($this->what, ['replied', 'mentioned'], true) && $author?->isStaff() && filled($support = config('support.email'))) {
            $mail->from($support, mb_substr(str_replace(['"', '<', '>'], '', "{$author->name} from ".(config('mail.from.name') ?: config('app.name'))), 0, 78));
        }

        return $mail
            ->subject("[{$this->ticket->number}] ".($private ? 'Ticket update' : $this->ticket->subject))
            ->replyTo(config('support.email'), config('app.name'))
            ->view(['mail.notice', 'mail.notice-text'], [
                'heading' => $heading,
                'body' => $private ? 'Sign in to read it.' : $body,
                'url' => url("/portal/tickets/{$this->ticket->id}"),
                'button' => $this->what === 'resolved' ? 'Rate our help' : 'Open ticket',
                'footer' => $private || ! InboundMail::isOn() ? null : InboundMail::MARKER,
            ])
            ->withSymfonyMessage(function (Email $email) use ($host): void {
                $threadId = "wt-{$this->ticket->id}.ticket@{$host}";
                $email->getHeaders()->addIdHeader('In-Reply-To', $threadId);
                $email->getHeaders()->addIdHeader('References', $threadId);
                // Asks mail servers not to send "out of office" replies back to us.
                $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
                $email->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'All');
            });
    }
}
