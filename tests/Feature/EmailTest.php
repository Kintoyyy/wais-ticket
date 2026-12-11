<?php

use App\Enums\CloseReason;
use App\Enums\EmailStatus;
use App\Enums\Role;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\InboundEmail;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\TicketRead;
use App\Models\User;
use App\Notifications\CompanyNotice;
use App\Notifications\CompanyTicketUpdate;
use App\Notifications\Invite;
use App\Notifications\MonitoringDown;
use App\Notifications\StaffAlert;
use App\Notifications\TicketAlert;
use App\Services\Mail\InboundMail;
use App\Services\Mail\IncomingEmail;
use App\Services\Tickets\TicketService;
use DirectoryTree\ImapEngine\Laravel\Facades\Imap;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    config(['support.email' => 'support@wais.test']);
    $this->telco = Telco::factory()->create();
    $this->sender = User::factory()->forTelco($this->telco)->create(['email' => 'Ana@islanet.test']);
    $this->agent = User::factory()->role(Role::Supervisor)->create();
    $this->tickets = app(TicketService::class);
    $this->ticket = $this->tickets->create(['subject' => 'PPPoE down', 'description' => 'x'], TicketSource::Portal, $this->sender);
    Notification::fake();
    $this->receive = function (array $with = []): ?InboundEmail {
        return app(InboundMail::class)->receive(new IncomingEmail(...['messageId' => fake()->uuid(), 'fromEmail' => 'ana@islanet.test', 'fromName' => 'Ana', 'subject' => 'Help', 'body' => 'It broke', ...$with]));
    };
});

// Coming in

it('opens a ticket for the sender\'s company and tells them its number', function () {
    $email = ($this->receive)(['subject' => 'Fwd: Re: Router down']);

    expect($email->status)->toBe(EmailStatus::Ticketed)
        ->and($email->ticket)->subject->toBe('Router down')->telco_id->toBe($this->telco->id)->source->toBe(TicketSource::Email)->requester_id->toBe($this->sender->id);
    Notification::assertSentTo($this->sender, fn (CompanyTicketUpdate $mail) => $mail->what === 'received');
});

it('adds a reply to its ticket', function (array $with) {
    $this->tickets->changeStatus($this->ticket, TicketStatus::WaitingTelco, $this->agent);
    $with = array_map(fn ($value) => str_replace(['{id}', '{number}'], [$this->ticket->id, $this->ticket->number], $value), $with);

    ($this->receive)([...$with, 'body' => "Still down\n\nOn Mon, Dec 7, 2026 at 9:00 AM Support <support@wais.test> wrote:\n> Is it fixed?"]);

    expect($this->ticket->messages()->sole())->body->toBe('Still down')->user_id->toBe($this->sender->id)->is_internal->toBeFalse()
        ->and($this->ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and(Ticket::count())->toBe(1);
})->with([
    'by mail headers' => [['references' => '<abc@gmail.com> <wt-{id}.ticket@wais.test>']],
    'by subject' => [['subject' => 'Re: [{number}] PPPoE down']],
]);

it('handles the same email only once', function () {
    ($this->receive)(['messageId' => 'same@x']);

    expect(($this->receive)(['messageId' => 'same@x']))->toBeNull()->and(Ticket::count())->toBe(2);
});

it('holds doubtful email for a person to sort', function (array $with, string $reason) {
    $email = ($this->receive)($with);

    expect($email)->status->toBe(EmailStatus::Triage)->reason->toContain($reason)->body->toBe('It broke')
        ->and(Ticket::count())->toBe(1);
    Notification::assertNotSentTo($this->sender, CompanyTicketUpdate::class);
})->with([
    'stranger' => [['fromEmail' => 'stranger@example.com'], 'know this sender'],
    'forged' => [['failedChecks' => true], 'forged'],
]);

it('never lets one company reach another\'s ticket by email', function () {
    $other = Ticket::factory()->create();

    $email = ($this->receive)(['subject' => "Re: [{$other->number}] secret"]);

    expect($email->status)->toBe(EmailStatus::Triage)->and($other->messages()->count())->toBe(0);
});

it('does not act on email from our own staff, whose address could be forged', function () {
    $email = ($this->receive)(['fromEmail' => $this->agent->email, 'subject' => "[{$this->ticket->number}]"]);

    expect($email->status)->toBe(EmailStatus::Triage)->and($this->ticket->messages()->count())->toBe(0);
});

it('ignores automatic replies', function (array $with) {
    expect(($this->receive)($with)->status)->toBe(EmailStatus::Ignored)->and(Ticket::count())->toBe(1);
})->with(['out of office' => [['automatic' => true]], 'bounce' => [['fromEmail' => 'mailer-daemon@x.test']], 'ourselves' => [['fromEmail' => 'support@wais.test']]]);

it('stops a flood from one sender', function () {
    foreach (range(1, 21) as $n) {
        $last = ($this->receive)();
    }

    expect($last->status)->toBe(EmailStatus::Triage);
});

it('keeps allowed attachments and names the ones it refused', function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

    $email = ($this->receive)(['files' => [['name' => '../../proof.png', 'contents' => $png], ['name' => 'virus.png', 'contents' => "MZ\x90\x00".str_repeat("\0", 200)]]]);

    expect($email->ticket->attachments()->sole())->name->toBe('proof.png')->mime_type->toBe('image/png')
        ->and($email->ticket->description)->toContain('Not accepted: virus.png');
});

it('reads the mailbox, including formatted email', function () {
    config(['imap.mailboxes.default.host' => 'imap.test']);
    $raw = "From: Ana <ana@islanet.test>\r\nTo: support@wais.test\r\nSubject: From the mailbox\r\nMessage-ID: <m1@islanet.test>\r\nDate: ".now()->toRfc2822String()."\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<style>p{}</style><p>Line &amp; one</p><p>Two</p>";
    Imap::fake('default', folders: [$folder = new FakeFolder('inbox', messages: [$message = new FakeMessage(1, contents: $raw)])]);

    $this->artisan('mail:fetch')->assertSuccessful();
    $this->artisan('mail:fetch')->assertSuccessful();

    expect(Ticket::where('subject', 'From the mailbox')->sole()->description)->toBe("Line & one\nTwo");
});

it('warns supervisors once when the mailbox stays unreadable', function () {
    config(['imap.mailboxes.default' => ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 1, 'username' => 'x', 'password' => 'x']]);
    Cache::forever('mail.failing_since', now()->subHour()->timestamp);

    $this->artisan('mail:fetch')->assertFailed();
    $this->artisan('mail:fetch')->assertFailed();

    Notification::assertSentToTimes($this->agent, StaffAlert::class, 1);
});

it('turns a held email into a ticket or a private note', function () {
    $first = ($this->receive)(['fromEmail' => 'a@example.com']);
    $second = ($this->receive)(['fromEmail' => 'b@example.com', 'body' => 'From a stranger']);

    $new = app(InboundMail::class)->openTicket($first, ['telco_id' => $this->telco->id], $this->agent);
    app(InboundMail::class)->addToTicket($second, $this->ticket, $this->agent);

    expect($new->contact_name)->toContain('a@example.com')
        ->and($this->ticket->messages()->sole())->is_internal->toBeTrue()->body->toContain('From a stranger')
        ->and(InboundEmail::where('status', EmailStatus::Triage)->count())->toBe(0);
});

// Going out

it('emails the company when a ticket is opened or closed', function () {
    $manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $sent = fn (User $to, string $what) => Notification::sent($to, CompanyTicketUpdate::class, fn ($mail) => $mail->what === $what)->count();

    $theirs = $this->tickets->create(['subject' => 'Slow', 'description' => 'x'], TicketSource::Portal, $this->sender);
    $ours = $this->tickets->create(['telco_id' => $this->telco->id, 'subject' => 'Called us', 'description' => 'x'], TicketSource::Phone, $this->agent);
    expect($sent($this->sender, 'received'))->toBe(1)->and($sent($manager, 'opened'))->toBe(1);

    $this->tickets->changeStatus($theirs, TicketStatus::Resolved, $this->agent);
    $this->tickets->changeStatus($theirs, TicketStatus::Closed, $this->agent);
    $this->tickets->changeStatus($ours, TicketStatus::Closed, $this->agent, CloseReason::OutOfScope);
    expect($sent($this->sender, 'resolved'))->toBe(1)->and($sent($this->sender, 'closed'))->toBe(0)->and($sent($manager, 'closed'))->toBe(1)
        ->and((string) (new CompanyTicketUpdate($ours, 'closed'))->toMail($manager)->render())->toContain('Out of scope');
});

it('says nothing about a merged ticket', function () {
    $copy = $this->tickets->create(['subject' => 'Same', 'description' => 'x'], TicketSource::Portal, $this->sender);
    $this->tickets->merge($copy, $this->ticket, $this->agent);

    Notification::assertNotSentTo($this->sender, CompanyTicketUpdate::class, fn ($mail) => $mail->what === 'closed');
});

it('asks for replies by email only when we would get them', function () {
    $html = fn () => (string) (new CompanyTicketUpdate($this->ticket, 'resolved'))->toMail($this->sender)->render();

    expect($html())->not->toContain('reply to this email');
    config(['mail.mailers.resend.password' => 're_key']);
    expect($html())->toContain('reply to this email');
});

it('emails the company a reply, but never an internal note', function () {
    $this->tickets->reply($this->ticket, $this->agent, 'secret thoughts', true, TicketSource::Staff);
    Notification::assertNotSentTo($this->sender, CompanyTicketUpdate::class);

    $this->tickets->reply($this->ticket, $this->agent, 'We are on it', false, TicketSource::Staff);

    Notification::assertSentTo($this->sender, function (CompanyTicketUpdate $mail) {
        $html = (string) $mail->toMail($this->sender)->render();

        return str_contains($html, 'We are on it') && ! str_contains($html, 'secret thoughts');
    });
    Notification::assertNotSentTo($this->agent, CompanyTicketUpdate::class);
});

it('tells an unverified address only that something happened', function () {
    $this->sender->forceFill(['email_verified_at' => null])->save();

    $this->tickets->reply($this->ticket, $this->agent, 'private details', false, TicketSource::Staff);

    Notification::assertSentTo($this->sender, function (CompanyTicketUpdate $mail) {
        $message = $mail->toMail($this->sender);

        return ! str_contains($message->subject.$message->render(), 'private details') && ! str_contains($message->subject, 'PPPoE');
    });
});

it('sends our replies from the support address, signed by whoever wrote them', function () {
    $this->agent->update(['name' => 'Kent Oy', 'job_title' => 'Systems Engineer']);
    $this->tickets->reply($this->ticket, $this->agent, 'Restarted the router', false, TicketSource::Staff);

    Notification::assertSentTo($this->sender, function (CompanyTicketUpdate $mail) {
        $message = $mail->toMail($this->sender);

        return $message->from === ['support@wais.test', 'Kent Oy from '.config('mail.from.name')] && str_contains(strip_tags($message->render()), "Restarted the router\n\n— Kent Oy\nSystems Engineer");
    });
});

it('does not email people who left or changed company', function (array $change) {
    $mail = new CompanyTicketUpdate($this->ticket, 'replied');
    $this->sender->forceFill($change instanceof Closure ? $change() : $change);

    expect($mail->via($this->sender))->toBe([]);
})->with(['left' => [['is_active' => false]], 'moved' => [['telco_id' => 999]]]);

it('emails managers about an automatic ticket once we reply', function () {
    $manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $ticket = $this->tickets->create(['telco_id' => $this->telco->id, 'subject' => 'Device down', 'description' => 'x'], TicketSource::LibreNms, null);
    Notification::assertNotSentTo($manager, CompanyTicketUpdate::class);

    $this->tickets->reply($ticket, $this->agent, 'Looking', false, TicketSource::Staff);

    Notification::assertSentTo($manager, CompanyTicketUpdate::class);
});

it('sends emails from their own queue, so slow background work never holds them up', function (string $notification) {
    expect((new ReflectionClass($notification))->newInstanceWithoutConstructor()->viaQueues()['mail'])->toBe('mail');
})->with([CompanyTicketUpdate::class, Invite::class, StaffAlert::class, TicketAlert::class, MonitoringDown::class, CompanyNotice::class]);

it('batches back-to-back replies into one email, enforces cooldown, and skips if already read', function () {
    $first = $this->tickets->reply($this->ticket, $this->agent, 'wag muna ipa manual set yung remote', false, TicketSource::Staff);
    $second = $this->tickets->reply($this->ticket, $this->agent, 'automatic na yan pag nag migrate na', false, TicketSource::Staff);

    // First reply is sent on mail (with a short batch delay) + database; second reply suppresses mail via cooldown.
    Notification::assertSentTo($this->sender, CompanyTicketUpdate::class, function (CompanyTicketUpdate $mail, array $channels) use ($first) {
        if ($mail->message?->id !== $first->id) {
            return false;
        }

        $rendered = strip_tags((string) $mail->toMail($this->sender)->render());

        return in_array('mail', $channels, true)
            && in_array('database', $channels, true)
            && array_key_exists('mail', $mail->delay)
            && ! array_key_exists('database', $mail->delay)
            && str_contains($rendered, 'wag muna ipa manual set yung remote')
            && str_contains($rendered, 'automatic na yan pag nag migrate na');
    });

    Notification::assertSentTo($this->sender, CompanyTicketUpdate::class, fn (CompanyTicketUpdate $mail, array $channels) => $mail->message?->id === $second->id
        && ! in_array('mail', $channels, true)
        && in_array('database', $channels, true));

    // Status emails like resolved are never suppressed by reply cooldown.
    expect((new CompanyTicketUpdate($this->ticket, 'resolved'))->shouldSend($this->sender, 'mail'))->toBeTrue();

    // When the client writes back, cooldown resets so staff's next answer emails them.
    $this->tickets->reply($this->ticket, $this->sender, 'Sige po, thanks!', false, TicketSource::Portal);
    $third = $this->tickets->reply($this->ticket, $this->agent, 'Migrated na po', false, TicketSource::Staff);

    Notification::assertSentTo($this->sender, CompanyTicketUpdate::class, fn (CompanyTicketUpdate $mail, array $channels) => $mail->message?->id === $third->id
        && in_array('mail', $channels, true));

    // If the client already read a message in the portal, no email is sent at all.
    $this->tickets->reply($this->ticket, $this->sender, 'Noted', false, TicketSource::Portal);
    $fourth = $this->tickets->reply($this->ticket, $this->agent, 'All good now', false, TicketSource::Staff);
    TicketRead::create([
        'ticket_id' => $this->ticket->id,
        'user_id' => $this->sender->id,
        'message_id' => $fourth->id,
        'read_at' => now(),
    ]);
    expect((new CompanyTicketUpdate($this->ticket, 'replied', $fourth))->shouldSend($this->sender, 'mail'))->toBeFalse();
});
