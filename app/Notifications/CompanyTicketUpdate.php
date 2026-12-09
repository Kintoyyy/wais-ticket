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
        // Checked again here, because a queued message may since have been made internal or the person moved.
        $allowed = $notifiable->is_active && $notifiable->telco_id === $this->ticket->telco_id && ! $this->message?->is_internal;

        return match (true) {
            ! $allowed => [],
            config('support.email_companies') => ['mail', 'database'],
            default => ['database'],
        };
    }

    /** Kept apart from slower work, so people hear straight away. @return array<string, string> */
    public function viaQueues(): array
    {
        return ['database' => 'alerts'];
    }

    public function toDatabase(object $notifiable): array
    {
        $title = match ($this->what) {
            'received' => "We got your message: {$this->ticket->number}",
            'resolved' => "Marked as fixed: {$this->ticket->number}",
            default => 'New reply from '.($this->message?->user?->name ?? config('app.name')),
        };

        return PanelNotification::make()
            ->title(e($title))
            ->body(e($this->what === 'replied' && $this->message ? str($this->message->body)->squish()->limit(140) : $this->ticket->subject))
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
            'resolved' => "{$this->ticket->number} is marked as fixed",
            default => "New reply on {$this->ticket->number}",
        };
        $body = match ($this->what) {
            'received' => "We'll reply here as soon as we can.",
            'resolved' => "If it still isn't working, reply to this email and the ticket opens again.",
            default => ($this->message?->user?->name ?? config('app.name')).":\n\n{$this->message?->body}",
        };
        $host = str(config('support.email'))->after('@')->value() ?: 'localhost';

        return (new MailMessage)
            ->subject("[{$this->ticket->number}] ".($private ? 'Ticket update' : $this->ticket->subject))
            ->replyTo(config('support.email'), config('app.name'))
            ->view(['mail.notice', 'mail.notice-text'], [
                'heading' => $heading,
                'body' => $private ? 'Sign in to read it.' : $body,
                'url' => url("/portal/tickets/{$this->ticket->id}"),
                'button' => $this->what === 'resolved' ? 'Rate our help' : 'Open ticket',
                'footer' => $private ? null : InboundMail::MARKER,
            ])
            ->withSymfonyMessage(function (Email $email) use ($host): void {
                $email->getHeaders()->addIdHeader('References', "wt-{$this->ticket->id}.ticket@{$host}");
                // Asks mail servers not to send "out of office" replies back to us.
                $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
                $email->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'All');
            });
    }
}
