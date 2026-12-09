<?php

namespace App\Services\Mail;

use App\Enums\EmailStatus;
use App\Enums\Role;
use App\Enums\TicketSource;
use App\Filament\Admin\Pages\Inbox;
use App\Filament\Admin\Resources\InboundEmailResource;
use App\Models\InboundEmail;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Tickets\TicketService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/** Turns emails into tickets and replies. Anything doubtful waits for a person to sort it. */
class InboundMail
{
    public const MARKER = '--- Reply above this line ---';

    private const HOURLY_LIMIT = 20;

    /** So a flood of junk doesn't become a flood of alerts. */
    private const TELL_EVERY_MINUTES = 5;

    private const MAX_FILES = 10;

    private const MAX_FILE_BYTES = 10 * 1024 * 1024;

    public function __construct(private TicketService $tickets) {}

    /** Whether emails people send us end up here. */
    public static function isOn(): bool
    {
        return filled(config('imap.mailboxes.default.host')) || ResendInbox::isOn();
    }

    /** Null when this email was handled before. */
    public function receive(IncomingEmail $mail): ?InboundEmail
    {
        if ($this->known($mail)) {
            return null;
        }

        $email = $this->describe($mail);

        $machine = $mail->automatic || $mail->fromEmail === '' || $mail->fromEmail === strtolower((string) config('support.email'))
            || preg_match('/^(mailer-daemon|postmaster|no-?reply)@/', $mail->fromEmail);

        if ($machine) {
            return $this->finish($email, EmailStatus::Ignored, 'Sent by a machine');
        }

        $sender = User::whereRaw('lower(email) = ?', [$mail->fromEmail])->where('is_active', true)->whereNotNull('telco_id')
            ->whereHas('telco', fn ($query) => $query->where('is_active', true))->first();
        [$ticket, $mismatch] = $this->ticketFor($mail, $sender);

        $doubt = match (true) {
            ! $sender?->isTelcoUser() => "We don't know this sender",
            $mail->failedChecks => 'The sender address may be forged',
            $mismatch => "Mentions a ticket that isn't their company's",
            InboundEmail::where('from_email', $mail->fromEmail)->where('created_at', '>=', now()->subHour())->count() >= self::HOURLY_LIMIT => 'Too many emails in an hour',
            default => null,
        };

        if ($doubt) {
            return $this->tellStaff($this->hold($email, $mail, $doubt));
        }

        try {
            return DB::transaction(function () use ($email, $mail, $sender, $ticket): InboundEmail {
                [$files, $refused] = $this->store($mail->files);
                $body = trim(($ticket ? $mail->reply() : $mail->body) ?: '(no text)');
                $body .= $refused ? "\n\n(Not accepted: ".implode(', ', $refused).')' : '';

                if ($ticket) {
                    $email->ticket_id = $this->tickets->reply($ticket, $sender, $body, false, TicketSource::Email, $files)->ticket_id;
                } else {
                    $new = $this->tickets->create(['subject' => $this->cleanSubject($mail->subject), 'description' => $body], TicketSource::Email, $sender, $files);
                    $email->ticket_id = $new->id;
                }

                return $this->finish($email, EmailStatus::Ticketed);
            });
        } catch (Throwable $e) {
            report($e);

            return $this->tellStaff($this->hold($email, $mail, 'Something went wrong adding this to a ticket'));
        }
    }

    /** Our staff want an older or ignored email on a ticket. */
    public function bringIn(IncomingEmail $mail): InboundEmail
    {
        $email = $this->known($mail) ?? $this->describe($mail);

        return $email->exists && $email->status !== EmailStatus::Ignored ? $email : $this->hold($email, $mail, 'Waiting for a ticket');
    }

    /** @param  array<string, mixed>  $data  telco_id, issue_type_id */
    public function openTicket(InboundEmail $email, array $data, User $actor): Ticket
    {
        return DB::transaction(function () use ($email, $data, $actor): Ticket {
            $email = $this->claim($email);
            $ticket = $this->tickets->create([
                'telco_id' => $data['telco_id'], 'issue_type_id' => $data['issue_type_id'] ?? null,
                'subject' => $this->cleanSubject($email->subject), 'description' => $email->body ?: '(no text)',
                'contact_name' => mb_substr(trim("{$email->from_name} <{$email->from_email}>"), 0, 255),
            ], TicketSource::Email, $actor, $email->files ?? []);
            $this->sorted($email, $ticket);

            return $ticket;
        });
    }

    /** Added as an internal note, because we can't be sure who wrote it. */
    public function addToTicket(InboundEmail $email, Ticket $ticket, User $actor): void
    {
        DB::transaction(function () use ($email, $ticket, $actor): void {
            $email = $this->claim($email);
            $this->tickets->reply($ticket, $actor, "Email from {$email->from_name} <{$email->from_email}>:\n\n{$email->body}", true, TicketSource::Email, $email->files ?? []);
            $this->sorted($email, $ticket);
        });
    }

    public function ignore(InboundEmail $email): void
    {
        $email->update(['status' => EmailStatus::Ignored]);
    }

    /** @return array{?Ticket, bool} the ticket, and whether it belongs to someone else */
    private function ticketFor(IncomingEmail $mail, ?User $sender): array
    {
        $ticket = null;

        if (preg_match('/\bwt-(\d+)\.ticket@/i', $mail->references, $found)) {
            $ticket = Ticket::find((int) $found[1]);
        } elseif (preg_match('/\[(WT-\d{6,})\]/i', $mail->subject, $found)) {
            $ticket = Ticket::firstWhere('number', strtoupper($found[1]));
        }

        $ticket = $ticket?->mergedInto ?? $ticket;

        return $ticket && $ticket->telco_id !== $sender?->telco_id ? [null, true] : [$ticket, false];
    }

    private function known(IncomingEmail $mail): ?InboundEmail
    {
        return InboundEmail::where('message_id', $mail->messageId)->when($mail->resendId, fn ($query, string $id) => $query->orWhere('resend_id', $id))->first();
    }

    private function describe(IncomingEmail $mail): InboundEmail
    {
        return new InboundEmail([
            'message_id' => $mail->messageId,
            'resend_id' => $mail->resendId,
            'thread_id' => $mail->threadId,
            'from_email' => mb_substr($mail->fromEmail, 0, 255),
            'from_name' => $mail->fromName ? mb_substr($mail->fromName, 0, 255) : null,
            'subject' => mb_substr($mail->subject, 0, 255),
        ]);
    }

    /** Tickets have their own alerts. This is for emails that aren't on one. */
    private function tellStaff(InboundEmail $email): InboundEmail
    {
        if (Cache::add('inbox.told', true, now()->addMinutes(self::TELL_EVERY_MINUTES))) {
            $url = $email->thread_id ? Inbox::getUrl(['thread' => $email->thread_id], panel: 'admin') : InboundEmailResource::getUrl(panel: 'admin');
            Notification::send(User::whereIn('role', Role::staff())->where('is_active', true)->get(), new StaffAlert('New email from '.($email->from_name ?: $email->from_email), $email->subject, $url));
        }

        return $email;
    }

    private function hold(InboundEmail $email, IncomingEmail $mail, string $reason): InboundEmail
    {
        [$files, $refused] = $this->store($mail->files);
        $email->fill(['ticket_id' => null, 'files' => $files, 'body' => $mail->body.($refused ? "\n\n(Not accepted: ".implode(', ', $refused).')' : '')]);

        return $this->finish($email, EmailStatus::Triage, $reason);
    }

    private function finish(InboundEmail $email, EmailStatus $status, ?string $reason = null): InboundEmail
    {
        $email->fill(compact('status', 'reason'))->save();

        return $email;
    }

    /** Two people sorting the same email must not both file it. */
    private function claim(InboundEmail $email): InboundEmail
    {
        return InboundEmail::where('status', EmailStatus::Triage)->lockForUpdate()->findOrFail($email->id);
    }

    private function sorted(InboundEmail $email, Ticket $ticket): void
    {
        $email->update(['status' => EmailStatus::Ticketed, 'ticket_id' => $ticket->id, 'body' => null, 'files' => null]);
    }

    private function cleanSubject(string $subject): string
    {
        return mb_substr(trim(preg_replace('/^(\s*(re|fwd?|aw)\s*:\s*)+/i', '', $subject)) ?: '(no subject)', 0, 255);
    }

    /**
     * @param  list<array{name: string, contents: string}>  $files
     * @return array{array<string, string>, list<string>} stored path => name, and the names we refused
     */
    private function store(array $files): array
    {
        $stored = $refused = [];
        $type = new \finfo(FILEINFO_MIME_TYPE);

        foreach ($files as $file) {
            $name = mb_substr(basename(str_replace('\\', '/', mb_scrub($file['name']))), 0, 200);
            $accepted = count($stored) < self::MAX_FILES && strlen($file['contents']) <= self::MAX_FILE_BYTES
                && in_array($type->buffer($file['contents']), TicketService::ATTACHMENT_TYPES, true);

            if (! $accepted) {
                $refused[] = $name;

                continue;
            }

            $path = TicketService::ATTACHMENT_DIR.'/'.Str::ulid();
            Storage::disk(TicketService::ATTACHMENT_DISK)->put($path, $file['contents']);

            // Trust only what the ticket itself will accept, or the whole email would be refused.
            if (in_array(Storage::disk(TicketService::ATTACHMENT_DISK)->mimeType($path), TicketService::ATTACHMENT_TYPES, true)) {
                $stored[$path] = $name;
            } else {
                Storage::disk(TicketService::ATTACHMENT_DISK)->delete($path);
                $refused[] = $name;
            }
        }

        return [$stored, $refused];
    }
}
