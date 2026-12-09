<?php

namespace App\Console\Commands;

use App\Filament\Admin\Pages\SystemCheck;
use App\Models\InboundEmail;
use App\Notifications\StaffAlert;
use App\Services\Mail\InboundMail;
use App\Services\Mail\IncomingEmail;
use App\Services\Support\OnCall;
use DirectoryTree\ImapEngine\Laravel\Facades\Imap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

class FetchMail extends Command
{
    protected $signature = 'mail:fetch';

    protected $description = 'Read new email from the support mailbox';

    private const WARN_AFTER_MINUTES = 15;

    public function handle(InboundMail $inbound, OnCall $onCall): int
    {
        if (blank(config('imap.mailboxes.default.host'))) {
            $this->line('The support mailbox is not set up.');

            return self::SUCCESS;
        }

        try {
            $this->fetch($inbound);
        } catch (Throwable $e) {
            report($e);
            $this->tellSupervisors($onCall);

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

        foreach ($inbox->messages()->since(now()->subDays(2))->withHeaders()->leaveUnread()->get() as $message) {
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

    private function tellSupervisors(OnCall $onCall): void
    {
        $since = Cache::rememberForever('mail.failing_since', fn () => now()->timestamp);

        if ($since <= now()->subMinutes(self::WARN_AFTER_MINUTES)->timestamp && Cache::add('mail.warned', true, now()->addHours(6))) {
            Notification::send($onCall->supervisors(), new StaffAlert('The support mailbox cannot be read', 'New emails are not becoming tickets. Check the mailbox yourself for now.', SystemCheck::getUrl(panel: 'admin'), urgent: true));
        }
    }
}
