<?php

namespace App\Notifications;

use App\Models\Ticket;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\Channels\TelegramChannel;
use App\Services\Mail\TicketEmail;
use App\Services\Pager\Semaphore;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/** One step of paging someone about an urgent ticket, by one channel. The pager sends these straight away, not queued. */
class PageAlert extends Notification
{
    /** The pager's names for them, and how Laravel sends each. */
    public const CHANNELS = ['web' => 'database', 'telegram' => TelegramChannel::class, 'sms' => SmsChannel::class, 'email' => 'mail'];

    public function __construct(public Ticket $ticket, public string $channel) {}

    public function via(object $notifiable): array
    {
        return [self::CHANNELS[$this->channel]];
    }

    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title("Urgent: {$this->ticket->number}")
            ->body(e("{$this->ticket->telco->name} · {$this->ticket->subject}. Press \"I'm on it\" on the ticket."))
            ->danger()
            ->actions([Action::make('view')->label('Open ticket')->url($this->url())->markAsRead()])
            ->getDatabaseMessage();
    }

    public function toTelegram(object $notifiable): string
    {
        $this->ticket->loadMissing(['telco', 'assignee', 'asset', 'site']);
        $location = collect([$this->ticket->asset?->traceName(), $this->ticket->site?->name])->filter()->implode(' · ');
        $excerpt = str((string) $this->ticket->description)->squish()->limit(180)->value();

        return collect([
            "🚨 Urgent: {$this->ticket->number} ({$this->ticket->severity->getLabel()})",
            $this->ticket->telco->name,
            $this->ticket->subject,
            $location !== '' ? "Device/Site: {$location}" : null,
            'Assigned: '.($this->ticket->assignee?->name ?? 'Unassigned'),
            $excerpt !== '' ? $excerpt : null,
            $this->url(),
        ])->filter()->implode("\n");
    }

    public function toSms(object $notifiable): string
    {
        // One text part: the title is shortened so the link always fits.
        $start = Semaphore::plain("{$this->ticket->number} {$this->ticket->severity->getLabel()}: {$this->ticket->telco->name}.");
        $end = ' '.$this->url();
        $room = Semaphore::MAX_LENGTH - strlen($start) - strlen($end) - 1;

        return Semaphore::fit($room >= 10 ? "{$start} ".Semaphore::fit($this->ticket->subject, $room).$end : $start.$end);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(TicketEmail::subject($this->ticket))
            ->view(['mail.notice', 'mail.notice-text'], [
                'badge' => 'Urgent · Needs acknowledgement',
                'tone' => 'danger',
                'heading' => $this->ticket->subject,
                'body' => 'Press "I\'m on it" on the ticket so the alerts stop.',
                'preview' => "Urgent · {$this->ticket->telco->name} · {$this->ticket->severity->getLabel()}",
                'meta' => TicketEmail::meta($this->ticket),
                'details' => TicketEmail::description($this->ticket),
                'latest' => TicketEmail::latestUpdate($this->ticket),
                'url' => $this->url(),
                'button' => 'Open ticket',
                'footer' => null,
                'end' => TicketEmail::staffFooter(),
            ])
            ->withSymfonyMessage(fn (Email $email) => TicketEmail::addHeaders($email, TicketEmail::thread($this->ticket->id)));
    }

    private function url(): string
    {
        return url("/admin/tickets/{$this->ticket->id}");
    }
}
