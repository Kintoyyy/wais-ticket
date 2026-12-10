<?php

namespace App\Notifications;

use App\Filament\Admin\Pages\MorningBriefing;
use App\Notifications\Channels\TelegramChannel;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** The morning briefing, by email, on Telegram if they use it, and in the bell. */
class MorningBriefingNotice extends Notification
{
    /** @param  array<string, mixed>  $briefing  What Briefing::for() gives. */
    public function __construct(public array $briefing) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return array_keys(array_filter([
            'database' => true,
            'mail' => $notifiable->email_verified_at !== null,
            TelegramChannel::class => config('services.telegram.bot_token') && $notifiable->telegram_chat_id,
        ]));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Your morning briefing: '.$this->line())
            ->view(['mail.briefing', 'mail.briefing-text'], ['heading' => 'Your morning briefing', 'briefing' => $this->briefing, 'name' => Str::before($notifiable->name, ' '), 'url' => MorningBriefing::getUrl(panel: 'admin')]);
    }

    public function toDatabase(object $notifiable): array
    {
        return PanelNotification::make()->title('Your morning briefing')->body(e($this->line()))->icon('heroicon-o-sun')->color('info')
            ->actions([Action::make('open')->label('Read it')->url(MorningBriefing::getUrl(panel: 'admin'))->markAsRead()])
            ->getDatabaseMessage();
    }

    public function toTelegram(object $notifiable): string
    {
        $todo = collect($this->briefing['todo'])->take(6)->map(fn (string $item) => "• {$item}");

        return collect(['☀️ Good morning, '.Str::before($notifiable->name, ' '), $this->line(), $todo->isNotEmpty() ? "\nToday:\n".$todo->implode("\n") : null, MorningBriefing::getUrl(panel: 'admin')])
            ->filter()->implode("\n");
    }

    /** The AI's headline, or the counts when it isn't on. */
    private function line(): string
    {
        if ($this->briefing['headline']) {
            return $this->briefing['headline'];
        }

        $facts = $this->briefing['facts'];

        return collect([
            count($facts['mine']['open_tickets']) + $facts['mine']['more_open_tickets'].' of your tickets open',
            $facts['tickets']['late_count'] ? "{$facts['tickets']['late_count']} late" : null,
            $facts['network']['devices_down_count'] ? "{$facts['network']['devices_down_count']} ".Str::plural('device', $facts['network']['devices_down_count']).' down' : null,
            $facts['network']['open_alerts_count'] ? "{$facts['network']['open_alerts_count']} open ".Str::plural('alert', $facts['network']['open_alerts_count']) : null,
        ])->filter()->implode(', ');
    }
}
