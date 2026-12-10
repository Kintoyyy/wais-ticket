<?php

use App\Enums\EmailStatus;
use App\Enums\Role;
use App\Enums\TicketSource;
use App\Filament\Admin\Pages\Inbox;
use App\Models\InboundEmail;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CompanyTicketUpdate;
use App\Notifications\StaffAlert;
use Filament\Facades\Filament;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

const THREAD = '11111111-1111-4111-8111-111111111111';
const EMAIL = '22222222-2222-4222-8222-222222222222';
const OTHER = '33333333-3333-4333-8333-333333333333';

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['app.require_staff_mfa' => false, 'support.email' => 'support@wais.test', 'services.resend.inbox' => 'our-inbox', 'mail.mailers.resend.password' => 're_key']);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create(['name' => 'Islanet']);
    $this->sender = User::factory()->forTelco($this->telco)->create(['email' => 'ana@islanet.test']);
    $this->agent = User::factory()->role(Role::Agent)->create();
    $this->actingAs($this->agent);

    $this->email = [
        'id' => EMAIL, 'direction' => 'inbound', 'from' => 'Ana Cruz <ana@islanet.test>', 'to' => ['support@wais.test'], 'cc' => [], 'bcc' => [], 'reply_to' => [],
        'subject' => 'PPPoE down', 'message_id' => '<m1@islanet.test>', 'html' => null, 'text' => 'Nobody can connect', 'attachments' => [], 'read' => false, 'received_at' => now()->toIso8601String(),
    ];
    $this->answers = ['PATCH /inboxes/our-inbox/threads/'.THREAD => Http::response([])];

    // Stands in for Resend.
    Http::fake(function (Request $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $thread = ['id' => THREAD, 'subject' => $this->email['subject'], 'from' => $this->email['from'], 'to' => $this->email['to'], 'cc' => [], 'bcc' => [], 'labels' => [], 'email_count' => 1, 'has_attachment' => false, 'has_draft' => false, 'read' => false, 'received_at' => $this->email['received_at'], 'folder' => 'inbox'];
        $raw = "From: {$this->email['from']}\r\nTo: support@wais.test\r\nSubject: {$this->email['subject']}\r\nMessage-ID: {$this->email['message_id']}\r\nContent-Type: text/plain\r\n\r\n{$this->email['text']}";

        return $this->answers["{$request->method()} {$path}"] ?? match (true) {
            $path === '/inboxes/our-inbox' => Http::response(['email_address' => 'support@wais.test', 'unread' => 3]),
            in_array($path, ['/inboxes/our-inbox/threads', '/inboxes/our-inbox/threads/search'], true) => Http::response(['data' => [$thread], 'has_more' => false]),
            $path === '/inboxes/our-inbox/threads/'.THREAD => Http::response($thread),
            $path === '/inboxes/our-inbox/threads/'.THREAD.'/emails' => Http::response(['data' => [$this->email], 'has_more' => false]),
            $path === '/emails/receiving/'.EMAIL => Http::response(['authentication' => ['dmarc' => 'pass'], 'raw' => ['download_url' => 'https://files.resend.test/raw']]),
            $path === '/raw' => Http::response($raw),
            $request->method() === 'POST' => Http::response(['id' => OTHER]),
            default => null,
        };
    });
    $this->sent = fn (string $end): array => Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), $end))->map(fn ($pair) => $pair[0]->data())->values()->all();
});

// Into tickets

it('turns an email to the inbox into a ticket, once', function () {
    $this->artisan('mail:fetch')->assertSuccessful();
    Cache::flush();
    $this->artisan('mail:fetch')->assertSuccessful();

    expect(Ticket::sole())->subject->toBe('PPPoE down')->description->toBe('Nobody can connect')->telco_id->toBe($this->telco->id)
        ->and(InboundEmail::sole())->thread_id->toBe(THREAD)->resend_id->toBe(EMAIL)
        ->and(Inbox::getNavigationBadge())->toBe('3');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.resend.com') && $request->hasHeader('Authorization', 'Bearer re_key'));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'files.resend.test') && $request->hasHeader('Authorization'));
});

it('asks staff about an email it is not sure of', function (string $problem) {
    match ($problem) {
        'stranger' => $this->email['from'] = 'Bob <bob@example.com>',
        'forged' => $this->answers['GET /emails/receiving/'.EMAIL] = Http::response(['authentication' => ['dmarc' => 'fail'], 'raw' => ['download_url' => 'https://files.resend.test/raw']]),
        'cannot be checked' => $this->answers['GET /emails/receiving/'.EMAIL] = Http::response([], 404),
    };

    $this->artisan('mail:fetch')->assertSuccessful();

    expect(InboundEmail::sole()->status)->toBe(EmailStatus::Triage)->and(Ticket::count())->toBe(0);
    Notification::assertSentTo($this->agent, fn (StaffAlert $alert) => str_contains($alert->url, 'inbox?thread='.THREAD));
})->with(['stranger', 'forged', 'cannot be checked']);

it('leaves old emails and the ones we sent alone', function (array $with) {
    $this->email = [...$this->email, ...$with];
    $this->artisan('mail:fetch')->assertSuccessful();

    expect(InboundEmail::count())->toBe(0);
})->with([[['received_at' => '2020-01-01T00:00:00Z']], [['direction' => 'outbound']]]);

it('tries again when Resend fails', function () {
    $this->answers['GET /emails/receiving/'.EMAIL] = Http::response([], 500);
    $this->artisan('mail:fetch')->assertFailed();
    unset($this->answers['GET /emails/receiving/'.EMAIL]);
    $this->artisan('mail:fetch')->assertSuccessful();

    expect(Ticket::count())->toBe(1);
});

// Reading

it('is only for our staff', function () {
    $this->get('/admin/inbox')->assertOk()->assertSee('Ana Cruz')->assertSee('Islanet');

    $this->actingAs($this->sender)->get('/admin/inbox')->assertForbidden();
    $this->get(route('inbox.file', [EMAIL, OTHER]))->assertForbidden();
});

it('opens an email with one trip to Resend, and marks it read afterwards', function () {
    $page = livewire(Inbox::class);
    $before = Http::recorded()->count();
    $page->call('open', THREAD)->assertSee('Nobody can connect');

    expect(Http::recorded()->slice($before)->map(fn (array $pair) => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all())
        ->toBe(['GET /inboxes/our-inbox/threads/'.THREAD.'/emails']);
});

it('shows an email and marks it read', function () {
    $this->withoutDefer();
    livewire(Inbox::class)->call('open', THREAD)->assertSee('Nobody can connect')->assertSee('Not on a ticket');

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request['read'] === true);
});

it('never runs what is in an email', function () {
    $this->email['html'] = '<p onclick="alert(1)">Hello</p><script>alert(2)</script><iframe src="https://evil.test"></iframe><a href="javascript:alert(3)">x</a><img src="https://track.test/a.png">';
    $page = livewire(Inbox::class)->call('open', THREAD);
    $html = $page->instance()->page($this->email);

    expect($html)->toContain('Hello', 'img-src data:"')->not->toContain('alert(', 'evil.test');
    $page->assertSee('Pictures are hidden')->assertSeeHtml('sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"')
        ->call('showPictures', EMAIL)->assertDontSee('Pictures are hidden');
});

it('ignores made-up conversations and folders', function () {
    livewire(Inbox::class)->call('open', '../../domains')->assertSet('thread', null)->call('show', 'x')->assertSet('folder', 'inbox')
        ->call('move', 'inbox')->assertNotFound();
});

it('says what is wrong when Resend refuses', function () {
    $this->answers['GET /inboxes/our-inbox/threads'] = Http::response(['message' => 'Restricted key'], 401);

    livewire(Inbox::class)->assertSee('It needs full access');
});

it('explains itself before it is connected', function () {
    config(['mail.mailers.resend.password' => null]);

    livewire(Inbox::class)->assertSee('connected yet')->assertActionHidden('compose');
    Http::assertNothingSent();
});

it('searches, and moves emails', function () {
    livewire(Inbox::class)->set('search', 'router')->call('open', THREAD)->call('move', 'archive')->assertSet('thread', null)->assertNotified();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/threads/search?') && $request['query'] === 'router');
    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && ($request['folder'] ?? null) === 'archive');
});

it('downloads files safely', function (string $name, string $type, string $how) {
    $this->answers['GET /emails/receiving/'.EMAIL.'/attachments/'.OTHER] = Http::response(['filename' => $name, 'download_url' => 'https://files.resend.test/raw']);

    $response = $this->get(route('inbox.file', [EMAIL, OTHER]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', $type);
    expect($response->headers->get('Content-Disposition'))->toStartWith($how)->and($response->streamedContent())->toContain('Nobody can connect');
})->with([['photo.png', 'image/png', 'inline'], ['page.html', 'application/octet-stream', 'attachment'], ["../a%b\n.svg", 'application/octet-stream', 'attachment']]);

// Sending

describe('with a ticket', function () {
    beforeEach(function () {
        $this->artisan('mail:fetch');
        $this->ticket = Ticket::sole();
        Notification::fake();
    });

    it('adds a reply to the ticket without emailing it twice', function () {
        $colleague = User::factory()->forTelco($this->telco)->create();
        $this->ticket->watchers()->attach($colleague);

        livewire(Inbox::class)->call('open', THREAD)->assertSee($this->ticket->number)
            ->fillForm(['body' => 'Fixed <b>now</b>', 'attachments' => [UploadedFile::fake()->createWithContent('a.txt', 'log')]])->call('reply')->assertHasNoFormErrors();

        [$sent] = ($this->sent)('/reply');
        expect($sent['text'])->toBe("Fixed <b>now</b>\n\n— {$this->agent->name}\nWais Ticket")->and($sent['html'])->toContain('Fixed &lt;b&gt;now')->and($sent['attachments'][0]['filename'])->toBe('a.txt')
            ->and($this->ticket->messages()->sole())->body->toBe('Fixed <b>now</b>')->is_internal->toBeFalse()
            ->and($this->ticket->attachments()->count())->toBe(1);
        Notification::assertNotSentTo($this->sender, CompanyTicketUpdate::class);
        Notification::assertSentTo($colleague, CompanyTicketUpdate::class);
    });

    it('keeps replies to outsiders from the company', function () {
        $this->email['from'] = 'Bob <bob@example.com>';
        // Resend's answers are kept for a few seconds.
        Cache::flush();

        livewire(Inbox::class)->call('open', THREAD)->fillForm(['body' => 'Between us'])->call('reply');

        expect($this->ticket->messages()->sole())->is_internal->toBeTrue()->body->toContain('bob@example.com', 'Between us');
    });

    it('keeps what they wrote when sending fails', function () {
        $this->answers['POST /inboxes/our-inbox/threads/'.THREAD.'/emails/'.EMAIL.'/reply'] = Http::response(['name' => 'daily_quota_exceeded'], 429);

        livewire(Inbox::class)->call('open', THREAD)->fillForm(['body' => 'Hello'])->call('reply')->assertNotified('You have used up your Resend emails for now.')->assertFormSet(['body' => 'Hello']);
        expect($this->ticket->messages()->count())->toBe(0);
    });
});

it('replies to one or to all', function (bool $all, array $cc) {
    $this->email = [...$this->email, 'to' => ['support@wais.test', 'Boss <Boss@islanet.test>'], 'cc' => ['noc@islanet.test', 'ana@islanet.test']];

    livewire(Inbox::class)->call('open', THREAD)->fillForm(['body' => 'Hi'])->call('reply', $all);

    expect(($this->sent)('/reply')[0]['cc'] ?? [])->toBe($cc);
})->with([[false, []], [true, ['boss@islanet.test', 'noc@islanet.test']]]);

it('sends a new email', function () {
    $this->agent->update(['job_title' => 'Network Engineer']);
    livewire(Inbox::class)->callAction('compose', ['to' => ['not an address'], 'subject' => 'Hi', 'body' => 'x'])->assertHasActionErrors();
    expect(($this->sent)('/drafts'))->toBe([]);

    livewire(Inbox::class)->callAction('compose', ['to' => ['bob@example.com'], 'subject' => 'Hi', 'body' => 'Hello'])->assertHasNoActionErrors()->assertNotified('Sent to bob@example.com');
    expect(($this->sent)('/drafts')[0])->to->toBe(['bob@example.com'])->subject->toBe('Hi')->text->toStartWith('Hello')->toEndWith("— {$this->agent->name}\nNetwork Engineer")
        ->and(($this->sent)('/drafts/'.OTHER.'/send'))->toHaveCount(1);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/send') && $request->hasHeader('Idempotency-Key'));
});

it('forwards an email', function () {
    livewire(Inbox::class)->call('open', THREAD)->callAction('forward', ['to' => ['bob@example.com'], 'note' => 'See this'], ['email' => EMAIL])->assertNotified('Forwarded');

    expect(($this->sent)('/emails/'.EMAIL.'/forward')[0])->to->toBe(['bob@example.com'])->text->toStartWith('See this')->toContain($this->agent->name);
});

it('opens a ticket from an email', function () {
    livewire(Inbox::class)->call('open', THREAD)->callAction('ticket', ['telco_id' => $this->telco->id])->assertRedirect();

    expect(Ticket::sole())->subject->toBe('PPPoE down')->source->toBe(TicketSource::Email)->description->toBe('Nobody can connect')
        ->and(InboundEmail::sole()->status)->toBe(EmailStatus::Ticketed);
    livewire(Inbox::class)->call('open', THREAD)->assertSee(Ticket::sole()->number)->assertDontSee('Not on a ticket');
});

it('says so when Resend cannot be reached', function () {
    Http::swap(new Factory);
    Http::fake(fn () => throw new ConnectionException('no'));

    livewire(Inbox::class)->assertSee('Resend did not answer');
});
