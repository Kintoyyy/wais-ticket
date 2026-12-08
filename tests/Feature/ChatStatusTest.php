<?php

use App\Enums\Role;
use App\Enums\TicketSource;
use App\Events\TicketSeen;
use App\Livewire\ActivityAlerts;
use App\Livewire\Guide;
use App\Livewire\TicketConversation;
use App\Models\Attachment;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\TicketRead;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Notification::fake();
    Filament::setCurrentPanel('admin');
    $this->travelTo(now()->startOfMinute());
    $this->agent = User::factory()->create(['name' => 'Ana Agent']);
    $this->telco = Telco::factory()->create();
    $this->customer = User::factory()->forTelco($this->telco)->create(['name' => 'Juan Customer']);
    $this->ticket = Ticket::factory()->for($this->telco)->create(['assignee_id' => $this->agent->id, 'requester_id' => $this->customer->id]);
    $this->reply = fn (User $from, string $body = 'Hello', bool $internal = false) => app(TicketService::class)
        ->reply($this->ticket->fresh(), $from, $body, $internal, $from->isStaff() ? TicketSource::Staff : TicketSource::Portal);
    $this->chat = function (User $as) {
        $this->actingAs($as->fresh());

        return livewire(TicketConversation::class, ['record' => $this->ticket]);
    };
});

it('shows when the other side has read a message', function () {
    ($this->reply)($this->agent);
    ($this->chat)($this->agent)->assertSee('Sent')->assertDontSee('Seen by');

    ($this->chat)($this->customer)->call('seen');

    $time = now()->timezone(config('app.display_timezone'))->format('g:i A');
    ($this->chat)($this->agent)->assertSee("Seen by Juan Customer, {$time}");
});

it('tells a company when we have seen their report', function () {
    ($this->chat)($this->customer)->assertSee('Sent');

    ($this->chat)($this->agent)->call('seen');

    ($this->chat)($this->customer)->assertSee('Seen by Ana Agent');
});

it('keeps the first time someone read it', function () {
    ($this->reply)($this->agent);
    ($this->chat)($this->customer)->call('seen');
    $first = TicketRead::where('user_id', $this->customer->id)->sole()->read_at;

    $this->travel(10)->minutes();
    ($this->chat)($this->customer)->call('seen');

    expect(TicketRead::where('user_id', $this->customer->id)->sole()->read_at->eq($first))->toBeTrue();
});

it('never lets a company know about internal notes', function () {
    $note = ($this->reply)($this->agent, 'SECRET', true);
    $colleague = User::factory()->create(['name' => 'Ben Agent']);
    ($this->chat)($colleague)->call('seen');

    Event::fake([TicketSeen::class]);
    ($this->chat)($this->customer)->call('seen')->assertDontSee('SECRET');

    expect(TicketRead::where(['user_id' => $this->customer->id, 'message_id' => $note->id])->exists())->toBeFalse();
    Event::assertNotDispatched(TicketSeen::class);
    ($this->chat)($this->agent)->assertSee('Seen by Ben Agent');

    $later = ($this->reply)($this->agent, 'SECRET too', true);
    ($this->chat)($colleague)->call('seen');
    Event::assertDispatched(TicketSeen::class, fn ($e) => array_map(fn ($c) => $c->name, $e->broadcastOn()) === ["private-ticket.{$this->ticket->id}.staff"]);
});

it('does not redraw the chat when nothing has changed', function () {
    $chat = ($this->chat)($this->agent);
    $drawn = $chat->get('drawn');

    $chat->call('check')->assertNotDispatched('ticket-updated');
    expect($chat->get('drawn'))->toBe($drawn);

    ($this->reply)($this->customer, 'Anyone there?');
    $chat->call('check')->assertDispatched('ticket-updated')->assertSee('Anyone there?');
});

it('shows who is online', function () {
    $this->actingAs($this->customer);
    $alerts = livewire(ActivityAlerts::class);
    ($this->chat)($this->agent)->assertSeeInOrder(['Juan Customer', 'Online']);

    $this->travel(10)->minutes();
    // A page left open in the background doesn't count.
    $this->actingAs($this->customer->fresh());
    $alerts->call('check', '');
    ($this->chat)($this->agent)->assertSee('Active 10 minutes ago')->assertDontSee('Online');
});

it('tells companies only whether we are here, not when we last were', function () {
    $this->agent->forceFill(['last_seen_at' => now()->subHours(3)])->save();

    ($this->chat)($this->customer)->assertSee('Offline')->assertDontSee('3 hours ago');
});

it('lists shared files beside the chat, without our private ones', function () {
    $note = ($this->reply)($this->agent, 'x', true);
    $file = fn (string $name, ?int $message) => Attachment::create(['ticket_id' => $this->ticket->id, 'ticket_message_id' => $message, 'path' => $name, 'name' => $name, 'mime_type' => 'image/jpeg', 'size' => 1]);
    $file('proof.jpg', null);
    $file('private.jpg', $note->id);

    $this->actingAs($this->agent)->get("/admin/tickets/{$this->ticket->id}")->assertOk()->assertSee('Shared files')->assertSee('proof.jpg')->assertSee('private.jpg');
    $this->actingAs($this->customer)->get("/portal/tickets/{$this->ticket->id}")->assertOk()->assertSee('Shared files')->assertSee('proof.jpg')->assertDontSee('private.jpg');
});

it('shows the guide at the first sign-in only', function () {
    $this->actingAs($this->agent)->get('/admin')->assertOk()->assertSee('Welcome, Ana Agent');
    $this->get('/admin/tickets')->assertDontSee('Welcome, Ana Agent');

    livewire(Guide::class)->call('finish');

    $this->actingAs($this->agent->fresh())->get('/admin')->assertDontSee('Welcome, Ana Agent')->assertSee('How to use this app');
    $this->get('/admin?guide=1')->assertSee('Welcome, Ana Agent');
});

it('waits until a temporary password has been replaced', function () {
    $this->customer->forceFill(['temporary_password_until' => now()->addDay()])->save();

    $this->actingAs($this->customer)->get('/portal/set-password')->assertOk()->assertDontSee('Welcome, Juan Customer');
});

it('guides people only through what they can use', function (Role $role, array $sees, array $misses) {
    $user = in_array($role, Role::telco(), true) ? User::factory()->forTelco($this->telco, $role)->create() : User::factory()->role($role)->create();
    $this->actingAs($user);
    $titles = array_column(livewire(Guide::class)->viewData('steps'), 'title');

    expect($titles)->toContain(...$sees)->and(array_intersect($titles, $misses))->toBe([]);
})->with([
    'admin' => [Role::Admin, ['Tickets', 'People', 'System check'], ['Report a problem']],
    'agent' => [Role::Agent, ['Tickets', 'Answering a ticket'], ['People', 'System check']],
    'manager' => [Role::TelcoManager, ['Report a problem', 'Your staff'], ['Companies']],
    'company staff' => [Role::TelcoUser, ['Report a problem'], ['Your staff', 'Companies']],
]);
