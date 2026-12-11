<?php

use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Events\TicketChanged;
use App\Events\UserActivity;
use App\Filament\Admin\Widgets\MyTickets;
use App\Filament\Admin\Widgets\NewTickets;
use App\Livewire\ActivityAlerts;
use App\Livewire\TicketConversation;
use App\Models\CannedReply;
use App\Models\PushSubscription;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Push\WebPush;
use App\Services\Tickets\TicketService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc';

beforeEach(function () {
    config(['app.require_staff_mfa' => false, 'support.push_key' => $this->key = tempnam(sys_get_temp_dir(), 'push').'.pem']);
    Http::preventStrayRequests();
    Filament::setCurrentPanel('admin');
    $this->agent = User::factory()->create();
    [$this->telco, $other] = Telco::factory()->count(2)->create()->all();
    $this->staff = User::factory()->forTelco($this->telco)->create();
    $this->outsider = User::factory()->forTelco($other)->create();
    $this->ticket = Ticket::factory()->for($this->telco)->create(['assignee_id' => $this->agent->id, 'requester_id' => $this->staff->id, 'status' => TicketStatus::Open]);
    $this->reply = fn (User $from, bool $internal = false, string $body = 'Hello there') => app(TicketService::class)
        ->reply($this->ticket->fresh(), $from, $body, $internal, $from->isStaff() ? TicketSource::Staff : TicketSource::Portal);
    $this->actingAs($this->agent);
});

afterEach(fn () => @unlink($this->key));

it('tells open pages about a reply, and only staff pages about an internal note', function () {
    Event::fake([TicketChanged::class]);
    $channels = fn (TicketChanged $event) => array_map(fn ($c) => $c->name, $event->broadcastOn());

    ($this->reply)($this->agent);
    Event::assertDispatched(TicketChanged::class, fn ($e) => in_array("private-ticket.{$this->ticket->id}", $channels($e)));

    Event::fake([TicketChanged::class]);
    ($this->reply)($this->agent, true);
    Event::assertDispatchedTimes(TicketChanged::class, 1);
    Event::assertDispatched(TicketChanged::class, fn ($e) => $channels($e) === ["private-ticket.{$this->ticket->id}.staff"] && $e->broadcastWith() === []);
});

it('lets people listen only to what they may see', function () {
    $driver = Broadcast::driver();
    $channels = $driver->getChannels();
    $may = fn (User $user, string $channel, mixed ...$args) => (bool) $channels[$channel]($user, ...$args);

    $this->actingAs($this->staff);
    expect($may($this->staff, 'ticket.{ticket}', $this->ticket))->toBeTrue()
        ->and($may($this->staff, 'ticket.{ticket}.staff', $this->ticket))->toBeFalse()
        ->and($may($this->outsider, 'ticket.{ticket}', $this->ticket))->toBeFalse()
        ->and($may($this->agent, 'ticket.{ticket}.staff', $this->ticket))->toBeTrue()
        ->and($may($this->staff, 'App.Models.User.{id}', $this->agent->id))->toBeFalse();

    $this->staff->forceFill(['is_active' => false])->save();
    expect($may($this->staff, 'ticket.{ticket}', $this->ticket))->toBeFalse();
});

it('pops up a reply once, then keeps quiet', function () {
    $alerts = livewire(ActivityAlerts::class);
    $alerts->call('check')->assertNotDispatched('databaseNotificationsSent');

    ($this->reply)($this->staff);
    $alerts->call('check')->assertNotified("New reply: {$this->ticket->number}")->assertDispatched('databaseNotificationsSent');
    livewire(ActivityAlerts::class)->call('check')->assertNotDispatched('databaseNotificationsSent');
});

it('does not pop up about the ticket they are already reading', function () {
    $alerts = livewire(ActivityAlerts::class);
    ($this->reply)($this->staff);

    $alerts->call('check', "/admin/tickets/{$this->ticket->id}")->assertNotNotified();

    expect($this->agent->unreadNotifications()->count())->toBe(0);
});

it('clears alerts about a ticket when it is opened', function () {
    ($this->reply)($this->staff);
    expect($this->agent->unreadNotifications()->count())->toBe(1);

    livewire(TicketConversation::class, ['record' => $this->ticket]);

    expect($this->agent->unreadNotifications()->count())->toBe(0);
});

it('alerts the company in the portal when we reply', function () {
    Event::fake([UserActivity::class]);

    ($this->reply)($this->agent, false, 'It is <b>fixed</b>');
    ($this->reply)($this->agent, true, 'SECRET');

    $note = $this->staff->notifications()->sole();
    expect($note->data['title'])->toBe('New reply from '.e($this->agent->name))
        ->and($note->data['actions'][0]['url'])->toEndWith("/portal/tickets/{$this->ticket->id}")
        ->and(json_encode($note->data))->not->toContain('SECRET');
    Event::assertDispatched(UserActivity::class);
    $this->actingAs($this->staff)->getJson('/alerts/latest')->assertOk()->assertJson(['body' => 'It is <b>fixed</b>']);
});

it('pushes to the devices of whoever should know, without any ticket details', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);
    app(WebPush::class)->subscribe($this->agent, ENDPOINT);

    ($this->reply)($this->staff);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        preg_match('/^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/', $request->header('Authorization')[0], $m);
        $decode = fn (string $s) => base64_decode(strtr($s, '-_', '+/'));
        $claims = json_decode($decode($m[2]), true);

        return $request->url() === ENDPOINT && $request->body() === '' && $claims['aud'] === 'https://fcm.googleapis.com'
            && $claims['exp'] <= now()->addDay()->timestamp && strlen($decode($m[3])) === 64 && strlen($decode($m[4])) === 65;
    });
});

it('signs pushes so that push services can check them', function () {
    $push = app(WebPush::class);
    $token = (new ReflectionMethod($push, 'token'))->invoke($push, ENDPOINT);
    [$head, $claims, $signature] = explode('.', $token);
    $raw = base64_decode(strtr($signature, '-_', '+/'));
    // Back to the form OpenSSL checks.
    $int = function (string $n): string {
        $n = ltrim($n, "\0");
        $n = ord($n[0]) > 127 ? "\0{$n}" : $n;

        return "\x02".chr(strlen($n)).$n;
    };
    $der = $int(substr($raw, 0, 32)).$int(substr($raw, 32));
    $public = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents($this->key)))['key'];

    expect(openssl_verify("{$head}.{$claims}", "\x30".chr(strlen($der)).$der, $public, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(fileperms($this->key) & 0777)->toBe(0600);
});

it('forgets devices that turned alerts off, and still delivers the notification', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response('', 410)]);
    app(WebPush::class)->subscribe($this->agent, ENDPOINT);

    ($this->reply)($this->staff);

    expect(PushSubscription::count())->toBe(0)->and($this->agent->notifications()->count())->toBe(1);
});

it('only accepts real push services', function (string $endpoint, bool $accepted) {
    livewire(ActivityAlerts::class)->call('subscribe', $endpoint);

    expect(PushSubscription::where('user_id', $this->agent->id)->exists())->toBe($accepted);
})->with([
    'Chrome' => [ENDPOINT, true],
    'Firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/abc', true],
    'iPhone' => ['https://web.push.apple.com/abc', true],
    'plain http' => ['http://fcm.googleapis.com/abc', false],
    'our own network' => ['https://127.0.0.1/abc', false],
    'lookalike' => ['https://fcm.googleapis.com.evil.test/abc', false],
    'odd port' => ['https://fcm.googleapis.com:8443/abc', false],
]);

it('moves a shared device to whoever signed in last', function () {
    app(WebPush::class)->subscribe($this->agent, ENDPOINT);
    app(WebPush::class)->subscribe($this->staff, ENDPOINT);

    expect(PushSubscription::sole()->user_id)->toBe($this->staff->id);
});

it('keeps the latest alert from people who are locked out', function () {
    $this->getJson('/alerts/latest')->assertOk();
    $this->agent->forceFill(['is_active' => false])->save();
    $this->actingAs($this->agent->fresh())->getJson('/alerts/latest')->assertForbidden();
    auth()->logout();
    $this->getJson('/alerts/latest')->assertUnauthorized();
});

it('shows new tickets and my tickets on the dashboard', function () {
    $new = Ticket::factory()->for($this->telco)->create(['status' => TicketStatus::New]);
    $done = Ticket::factory()->for($this->telco)->create(['status' => TicketStatus::Resolved, 'assignee_id' => $this->agent->id]);
    ($this->reply)($this->staff);

    livewire(NewTickets::class)->assertCanSeeTableRecords([$new])->assertCanNotSeeTableRecords([$this->ticket, $done]);
    livewire(MyTickets::class)->assertCanSeeTableRecords([$this->ticket])->assertCanNotSeeTableRecords([$new, $done])->assertSee('They replied');
});

it('groups messages, and puts ours on the right', function () {
    ($this->reply)($this->staff, false, 'First');
    ($this->reply)($this->staff, false, 'Second');
    ($this->reply)($this->agent, false, 'Ours');

    $rows = collect(livewire(TicketConversation::class, ['record' => $this->ticket])->viewData('timeline'))->whereNotNull('body')->values();
    expect($rows->pluck('ours')->all())->toBe([false, false, true])->and($rows->pluck('starts')->all())->toBe([true, false, true]);

    $this->actingAs($this->staff);
    $rows = collect(livewire(TicketConversation::class, ['record' => $this->ticket])->viewData('timeline'))->whereNotNull('body')->values();
    expect($rows->pluck('ours')->all())->toBe([true, true, false]);
});

it('inserts saved replies for staff only', function () {
    $saved = CannedReply::create(['title' => 'Hi', 'body' => 'We are checking.']);

    livewire(TicketConversation::class, ['record' => $this->ticket])->call('insertReply', $saved->id)->assertSet('data.body', 'We are checking.');

    $this->actingAs($this->staff);
    livewire(TicketConversation::class, ['record' => $this->ticket])->call('insertReply', $saved->id)->assertForbidden();
});

it('highlights LibreNMS recovered messages in green', function () {
    $tickets = app(TicketService::class);
    $tickets->reply($this->ticket, null, "LibreNMS: new alert\n• alta-csw1: Link Down", false, TicketSource::LibreNms);
    $tickets->reply($this->ticket, null, "LibreNMS: recovered\n• alta-csw1: Link Down", false, TicketSource::LibreNms);
    ($this->reply)($this->staff, false, 'LibreNMS: recovered manually');

    $component = livewire(TicketConversation::class, ['record' => $this->ticket]);
    $rows = collect($component->viewData('timeline'))->whereNotNull('body')->values();

    expect($rows->pluck('recovered')->all())->toBe([false, true, false]);
    $component->assertSeeHtml('wt-recovered');
});
