<?php

namespace App\Notifications;

use App\Models\Ticket;
use App\Notifications\Channels\TelegramChannel;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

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
        return array_keys(array_filter([
            'database' => true,
            TelegramChannel::class => config('services.telegram.bot_token') && $notifiable->telegram_chat_id,
        ]));
    }

    /** Kept apart from slower work, so people hear straight away. @return array<string, string> */
    public function viaQueues(): array
    {
        return ['database' => 'alerts', TelegramChannel::class => 'alerts'];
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
        return implode("\n", [
            $this->headline(),
            $this->ticket->telco->name,
            $this->ticket->subject,
            $this->ticket->severity->getLabel(),
            $this->url(),
        ]);
    }

    private function headline(): string
    {
        $what = match ($this->what) {
            'assigned' => 'Assigned to you',
            'replied' => 'New reply',
            default => 'New ticket',
        };

        return "{$what}: {$this->ticket->number}";
    }

    private function url(): string
    {
        return url("/admin/tickets/{$this->ticket->id}");
    }
}
