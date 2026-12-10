<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Something our own staff should act on. Urgent ones are emailed as well. */
class StaffAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public string $title, public string $body, public ?string $url = null, public bool $urgent = false)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return array_keys(array_filter([
            'database' => true,
            TelegramChannel::class => config('services.telegram.bot_token') && $notifiable->telegram_chat_id,
            'mail' => $this->urgent && config('support.urgent_emails') && $notifiable instanceof User && $notifiable->wantsEmail('urgent'),
        ]));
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
        return (new MailMessage)->subject($this->title)->view(['mail.notice', 'mail.notice-text'], [
            'heading' => $this->title, 'body' => $this->body, 'url' => $this->url, 'button' => 'Open', 'footer' => null,
        ]);
    }
}
