<?php

namespace App\Notifications;

use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Services\Mail\TicketEmail;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/** Tells our staff about a ticket. Never sent to telco users. */
class TicketAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public Ticket $ticket, public string $what)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        // Routine monitoring alerts already go to the bell, Telegram and pager; only total outages (S1) or direct assignments email.
        $automatedNoise = $this->what !== 'assigned'
            && $this->ticket->source === TicketSource::LibreNms
            && $this->ticket->severity !== Severity::S1;

        return array_keys(array_filter([
            'database' => true,
            TelegramChannel::class => config('services.telegram.bot_token') && $notifiable->telegram_chat_id,
            // Replies and mentions come too often to email each one.
            'mail' => ! in_array($this->what, ['replied', 'mentioned'], true) && ! $automatedNoise && config('support.ticket_emails') && $notifiable instanceof User
                && $notifiable->wantsEmail($this->what === 'assigned' ? 'assigned' : 'new_ticket'),
        ]));
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel === 'mail' && $notifiable instanceof User) {
            return TicketEmail::claimCooldown($this->ticket->id, $notifiable->id);
        }

        return true;
    }

    /** Kept apart from slower work, so people hear straight away. @return array<string, string> */
    public function viaQueues(): array
    {
        return ['database' => 'alerts', TelegramChannel::class => 'alerts', 'mail' => 'mail'];
    }

    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()
            ->title($this->headline())
            ->body(e("{$this->ticket->telco->name} · {$this->ticket->subject}"))
            ->color($this->ticket->severity->getColor())
            ->actions([Action::make('view')->label('Open ticket')->url($this->url())->markAsRead()])
            ->getDatabaseMessage();
    }

    public function toTelegram(object $notifiable): string
    {
        $this->ticket->loadMissing(['telco', 'assignee', 'asset', 'site']);
        $location = collect([$this->ticket->asset?->traceName(), $this->ticket->site?->name])->filter()->implode(' · ');
        $excerpt = str((string) $this->ticket->description)->squish()->limit(180)->value();

        return collect([
            $this->headline(),
            "{$this->ticket->telco->name} · {$this->ticket->severity->getLabel()}",
            $this->ticket->subject,
            $location !== '' ? "Device/Site: {$location}" : null,
            'Assigned: '.($this->ticket->assignee?->name ?? 'Unassigned'),
            $excerpt !== '' ? $excerpt : null,
            $this->url(),
        ])->filter()->implode("\n");
    }

    public function toMail(object $notifiable): MailMessage
    {
        $label = $this->label();

        return (new MailMessage)
            ->subject(TicketEmail::subject($this->ticket))
            ->view(['mail.notice', 'mail.notice-text'], [
                'badge' => $label,
                'tone' => $this->ticket->severity->getColor(),
                'heading' => $this->ticket->subject,
                'body' => null,
                'preview' => "{$label} · {$this->ticket->telco->name} · {$this->ticket->severity->getLabel()}",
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

    private function label(): string
    {
        return match ($this->what) {
            'assigned' => 'Assigned to you',
            'replied' => 'New reply',
            'mentioned' => 'Mentioned you',
            default => 'New ticket',
        };
    }

    private function headline(): string
    {
        return "{$this->label()}: {$this->ticket->number}";
    }

    private function url(): string
    {
        return url("/admin/tickets/{$this->ticket->id}");
    }
}
