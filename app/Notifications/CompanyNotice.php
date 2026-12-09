<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** An email to a company about something that isn't a ticket conversation. */
class CompanyNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(public string $subject, public string $body, public string $url, public string $button)
    {
        $this->afterCommit();
    }

    /** Emails have their own worker, so slow background work never holds them up. @return array<string, string> */
    public function viaQueues(): array
    {
        return ['mail' => 'mail'];
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->subject)->view(['mail.notice', 'mail.notice-text'], [
            'heading' => $this->subject, 'body' => $this->body, 'url' => $this->url, 'button' => $this->button, 'footer' => null,
        ]);
    }
}
