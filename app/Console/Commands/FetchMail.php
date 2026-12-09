<?php

namespace App\Console\Commands;

use App\Filament\Admin\Pages\SystemCheck;
use App\Models\InboundEmail;
use App\Notifications\StaffAlert;
use App\Services\Mail\InboundMail;
use App\Services\Mail\InboxException;
use App\Services\Mail\IncomingEmail;
use App\Services\Mail\ResendInbox;
use App\Services\Support\OnCall;
use DirectoryTree\ImapEngine\Laravel\Facades\Imap;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

class FetchMail extends Command
{
    protected $signature = 'mail:fetch';

    protected $description = 'Read new email from the support mailbox';

    /** Older emails stay where they are. */
    private const DAYS = 2;

    private const WARN_AFTER_MINUTES = 15;

    public function handle(InboundMail $inbound, ResendInbox $inbox, OnCall $onCall): int
    {
        if (! InboundMail::isOn()) {
            $this->line('The support mailbox is not set up.');

            return self::SUCCESS;
        }

        try {
            if (filled(config('imap.mailboxes.default.host'))) {
                $this->fetch($inbound);
            }

            if (ResendInbox::isOn()) {
                $this->fetchInbox($inbox, $inbound);
            }
        } catch (Throwable $e) {
            report($e);
            $this->tellSupervisors($onCall, $e);

            return self::FAILURE;
        }

        Cache::forever('mail.fetched_at', now()->timestamp);
        Cache::forget('mail.warned');
        Cache::forget('mail.failing_since');

        return self::SUCCESS;
    }

    /** Found by date, not by "unread", so opening an email elsewhere never hides it from us. */
    private function fetch(InboundMail $inbound): void
    {
        $inbox = Imap::mailbox('default')->inbox();

        foreach ($inbox->messages()->since(now()->subDays(self::DAYS))->withHeaders()->leaveUnread()->get() as $message) {
            if (InboundEmail::where('message_id', IncomingEmail::idOf($message))->exists()) {
                continue;
            }

            $full = $inbox->messages()->withHeaders()->withBody()->leaveUnread()->find($message->uid());

            if ($full) {
                $inbound->receive(IncomingEmail::fromImap($full));
                $full->markSeen();
            }
        }
    }

    /** Leaves them unread, so staff still see which are new. */
    private function fetchInbox(ResendInbox $inbox, InboundMail $inbound): void
    {
        $oldest = now()->subDays(self::DAYS);
        $failed = null;
        Cache::put('inbox.unread', (int) ($inbox->details()['unread'] ?? 0), now()->addHour());

        foreach ($inbox->threads(limit: 100)['data'] as $thread) {
            $state = "{$thread['received_at']}|{$thread['email_count']}";

            if (Carbon::parse($thread['received_at'])->lt($oldest) || Cache::get("inbox.fetched.{$thread['id']}") === $state) {
                continue;
            }

            try {
                foreach ($inbox->emails($thread['id']) as $email) {
                    if ($email['direction'] === 'inbound' && Carbon::parse($email['received_at'])->gte($oldest) && ! InboundEmail::where('resend_id', $email['id'])->exists()) {
                        $inbound->receive($inbox->read($thread['id'], $email));
                    }
                }

                Cache::put("inbox.fetched.{$thread['id']}", $state, now()->addDays(self::DAYS + 1));
            } catch (Throwable $e) {
                // One bad email must not hold up the rest.
                $failed = $e;
            }
        }

        throw_if($failed, $failed);
    }

    private function tellSupervisors(OnCall $onCall, Throwable $e): void
    {
        $since = Cache::rememberForever('mail.failing_since', fn () => now()->timestamp);

        if ($since <= now()->subMinutes(self::WARN_AFTER_MINUTES)->timestamp && Cache::add('mail.warned', true, now()->addHours(6))) {
            Notification::send($onCall->supervisors(), new StaffAlert('The support mailbox cannot be read', 'New emails are not becoming tickets. Check the mailbox yourself for now.'.($e instanceof InboxException ? " {$e->getMessage()}" : ''), SystemCheck::getUrl(panel: 'admin'), urgent: true));
        }
    }
}
