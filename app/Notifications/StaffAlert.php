<?php

namespace App\Notifications;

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

/** Something our own staff should act on. Urgent ones are emailed as well unless email is turned off. */
class StaffAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /**
     * @param  array<string, ?string>  $meta
     * @param  ?array{author: string, time: string, body: string}  $latest
     */
    public function __construct(
        public string $title,
        public string $body,
        public ?string $url = null,
        public bool $urgent = false,
        public ?bool $email = null,
        public ?int $ticketId = null,
        public ?string $subject = null,
        public ?string $heading = null,
        public ?string $mailBody = null,
        public ?string $thread = null,
        public ?string $preview = null,
        public ?string $badge = null,
        public array $meta = [],
        public ?string $details = null,
        public ?array $latest = null,
        public string $button = 'Open',
    ) {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return array_keys(array_filter([
            'database' => true,
            TelegramChannel::class => config('services.telegram.bot_token') && $notifiable->telegram_chat_id,
            'mail' => ($this->email ?? $this->urgent) && config('support.urgent_emails') && $notifiable instanceof User && $notifiable->wantsEmail('urgent'),
        ]));
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel === 'mail' && $this->ticketId && $notifiable instanceof User) {
            return TicketEmail::claimCooldown($this->ticketId, $notifiable->id);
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
            ->title($this->title)
            ->body(e($this->body))
            ->color($this->urgent ? 'danger' : 'warning')
            ->actions($this->url ? [Action::make('view')->label('Open')->url($this->url)->markAsRead()] : [])
            ->getDatabaseMessage();
    }

    public function toTelegram(object $notifiable): string
    {
        return collect([$this->urgent ? '🚨 '.$this->title : $this->title, $this->body, $this->url])->filter()->implode("\n");
    }

    public function toMail(object $notifiable): MailMessage
    {
        $body = $this->mailBody ?? $this->body;

        return (new MailMessage)
            ->subject($this->subject ?? $this->title)
            ->view(['mail.notice', 'mail.notice-text'], [
                'heading' => $this->heading ?? $this->title,
                'body' => $body,
                'preview' => $this->preview ?? str($body)->squish()->limit(140)->value(),
                'badge' => $this->badge,
                'tone' => $this->urgent ? 'danger' : 'warning',
                'meta' => $this->meta,
                'details' => $this->details,
                'latest' => $this->latest,
                'url' => $this->url,
                'button' => $this->button,
                'footer' => null,
                'end' => TicketEmail::staffFooter(),
            ])
            ->withSymfonyMessage(fn (Email $email) => TicketEmail::addHeaders($email, $this->thread));
    }
}
