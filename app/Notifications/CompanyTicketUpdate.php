<?php

namespace App\Notifications;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\TicketRead;
use App\Models\User;
use App\Services\Mail\InboundMail;
use App\Services\Mail\TicketEmail;
use Filament\Actions\Action;
use Filament\Notifications\Notification as PanelNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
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

        // Give back-to-back chat replies a short window to combine, and skip emailing if they already read it in the portal.
        if (in_array($this->what, ['replied', 'mentioned'], true)) {
            $this->delay(['mail' => now()->addMinutes(TicketEmail::COMPANY_REPLY_BATCH_MINUTES)]);
        }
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

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel !== 'mail' || ! $notifiable instanceof User || ! in_array($this->what, ['replied', 'mentioned'], true)) {
            return true;
        }

        if ($this->message && $this->unreadReplyBurst($notifiable)->isEmpty()) {
            return false;
        }

        return TicketEmail::claimCompanyReplyCooldown($this->ticket->id, $notifiable->id);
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
            default => $this->formatReplyBody($notifiable),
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

    /**
     * Unread public replies sent since this message (up to 10), stopping if the recipient replied in between.
     *
     * @return Collection<int, TicketMessage>
     */
    private function unreadReplyBurst(User $notifiable): Collection
    {
        if (! $this->message) {
            return collect();
        }

        $recent = TicketMessage::withoutGlobalScopes()
            ->with('user')
            ->where('ticket_id', $this->ticket->id)
            ->where('id', '>=', $this->message->id)
            ->where('is_internal', false)
            ->whereNull('unsent_at')
            ->orderBy('id')
            ->limit(10)
            ->get();

        $burst = collect();

        foreach ($recent as $item) {
            if ($item->user_id === $notifiable->id) {
                break;
            }

            $burst->push($item);
        }

        if ($burst->isEmpty()) {
            return $burst;
        }

        $readIds = TicketRead::query()
            ->where('ticket_id', $this->ticket->id)
            ->where('user_id', $notifiable->id)
            ->whereIn('message_id', $burst->pluck('id'))
            ->pluck('message_id')
            ->all();

        return $burst->reject(fn (TicketMessage $m) => in_array($m->id, $readIds, true))->values();
    }

    private function formatReplyBody(object $notifiable): string
    {
        $messages = $notifiable instanceof User && $this->message
            ? $this->unreadReplyBurst($notifiable)
            : collect([$this->message])->filter();

        if ($messages->isEmpty() && $this->message) {
            $messages = collect([$this->message]);
        }

        if ($messages->count() <= 1) {
            $only = $messages->first();

            return "{$only?->body}\n\n".$this->sign($only?->user);
        }

        $sameAuthor = $messages->pluck('user_id')->unique()->count() === 1;

        if ($sameAuthor) {
            $combined = $messages->pluck('body')->filter()->implode("\n\n");

            return "{$combined}\n\n".$this->sign($messages->last()->user);
        }

        return $messages->map(function (TicketMessage $item): string {
            $who = $item->user?->name ?? config('app.name');

            return "{$who}:\n{$item->body}";
        })->implode("\n\n");
    }

    private function sign(?User $user): string
    {
        return $user?->isStaff()
            ? $user->signature()
            : '— '.($user?->name ?? config('app.name'));
    }
}
