<?php

namespace App\Notifications;

use App\Models\Telco;
use App\Notifications\Channels\TelegramChannel;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class MonitoringDown extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public Telco $telco, public string $error)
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
        return PanelNotification::make()->title($this->headline())->body($this->error)->danger()->getDatabaseMessage();
    }

    public function toTelegram(object $notifiable): string
    {
        return "{$this->headline()}\n{$this->error}";
    }

    private function headline(): string
    {
        return "{$this->telco->name} is not being monitored";
    }
}
