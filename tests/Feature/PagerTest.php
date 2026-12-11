<?php

use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Filament\Admin\Pages\Settings\PagerSettings;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket;
use App\Filament\Auth\StaffProfile;
use App\Models\OnCallShift;
use App\Models\PagerCall;
use App\Models\Team;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Pager\Ntfy;
use App\Services\Tickets\TicketService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    $this->freezeSecond();
    config(['support.pager.enabled' => true, 'app.require_staff_mfa' => false, 'app.url' => 'https://tickets.example.com']);
    URL::forceRootUrl('https://tickets.example.com');
    URL::forceScheme('https');
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create();
    $this->client = User::factory()->forTelco($this->telco)->create();
    $person = fn (Role $role) => tap(User::factory()->role($role)->create(), fn (User $user) => $user->forceFill(['ntfy_topic' => Ntfy::newTopic()])->save());
    [$this->agent, $this->boss] = [$person(Role::Agent), $person(Role::Supervisor)];
    OnCallShift::create(['user_id' => $this->agent->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay()]);
    $this->tickets = app(TicketService::class);
    $this->file = fn (string $severity = 's1', ?User $actor = null): Ticket => $this->tickets->create(
        ['telco_id' => $this->telco->id, 'subject' => 'All down', 'description' => 'x', 'severity' => $severity], TicketSource::Portal, $actor ?? $this->client)->fresh();

    // A pretend ntfy.
    $this->rang = $this->told = [];
    $this->problem = null;
    Http::fake(function (Request $request) {
        if ($problem = $this->problem ? ($this->problem)($request) : null) {
            return $problem;
        }

        $request['priority'] === 5 ? $this->rang[] = $request['topic'] : $this->told[$request['topic']] = $request['message'];

        return Http::response(['id' => 'x']);
    });
    $this->button = fn (): string => collect(Http::recorded())->map(fn ($pair) => $pair[0])->last(fn (Request $r) => $r['priority'] === 5)['actions'][0]['url'];
    $this->minutes = function (int $minutes): void {
        foreach (range(1, $minutes) as $i) {
            $this->travel(1)->minutes();
            $this->artisan('tickets:ring')->assertSuccessful();
        }
    };
});

it('rings whoever is on call at once, until it stops being urgent', function () {
    $ticket = ($this->file)();
    Http::assertSent(fn (Request $r) => $r->url() === 'https://ntfy.sh' && $r['topic'] === $this->agent->ntfy_topic && $r['priority'] === 5
        && str_contains($r['title'], $ticket->number) && str_contains($r['message'], 'All down') && $r['actions'][1]['url'] === "https://tickets.example.com/admin/tickets/{$ticket->id}");
    ($this->minutes)(2);
    expect($this->rang)->toBe(array_fill(0, 3, $this->agent->ntfy_topic));

    $this->tickets->updateDetails($ticket->fresh(), ['severity' => Severity::S3], $this->boss);
    ($this->minutes)(3);
    expect($this->rang)->toHaveCount(3)->and($this->told)->toBe([$this->agent->ntfy_topic => 'This no longer needs you.']);
});

it('slows down after a while, so the free limit lasts', function () {
    ($this->file)();
    config(['support.pager.escalate_minutes' => 60]);
    ($this->minutes)(30);

    // Five quick ones, then every 5 minutes.
    expect(count($this->rang))->toBeGreaterThanOrEqual(10)->toBeLessThanOrEqual(12);
});

it('rings one alert at a time, however many tickets there are', function () {
    ($this->file)();
    ($this->file)();

    expect($this->rang)->toHaveCount(1);
});

it('rings supervisors too when nobody answers in time', function () {
    ($this->file)();
    ($this->minutes)(4);
    expect($this->rang)->not->toContain($this->boss->ntfy_topic);

    ($this->minutes)(2);
    expect($this->rang)->toContain($this->boss->ntfy_topic);
});

it('stops everyone once one person presses the button, and says who', function () {
    $ticket = ($this->file)();
    ($this->minutes)(5);
    auth()->logout();
    $button = collect(Http::recorded())->map(fn ($pair) => $pair[0])->last(fn (Request $r) => $r['topic'] === $this->boss->ntfy_topic)['actions'][0]['url'];
    $this->post($button)->assertNoContent();

    expect($ticket->fresh()->acknowledged_by_id)->toBe($this->boss->id)
        ->and($this->told)->toBe([$this->agent->ntfy_topic => "{$this->boss->name} is on it."])
        ->and($ticket->events()->where('type', 'acknowledged')->sole()->user_id)->toBe($this->boss->id);
    $this->actingAs($this->boss)->get("/admin/tickets/{$ticket->id}")->assertSee('Acknowledged by')->assertSee("{$this->boss->name} is on it")->assertDontSee('Nobody is on this yet');

    $count = count($this->rang);
    ($this->minutes)(10);
    expect($this->rang)->toHaveCount($count);
    $this->actingAs($this->client)->get("/portal/tickets/{$ticket->id}")->assertOk()->assertDontSee('is on it')->assertDontSee('Rang ');
});

it('only lets the right button answer', function () {
    $ticket = ($this->file)();
    $button = ($this->button)();
    $this->get($button)->assertMethodNotAllowed();
    $this->post(Str::before($button, '?'))->assertForbidden();
    $this->post(str_replace('/pager/', '/pager/9', $button))->assertStatus(404);

    $this->agent->forceFill(['is_active' => false])->save();
    $this->post($button)->assertForbidden();
    $this->agent->forceFill(['is_active' => true])->save();
    $this->travel(5)->hours();
    $this->post($button)->assertForbidden();

    expect($ticket->fresh()->acknowledged_at)->toBeNull();
});

it('ignores an old button once the problem comes back', function () {
    $ticket = ($this->file)();
    $button = ($this->button)();
    $this->tickets->changeStatus($ticket, TicketStatus::Resolved, null);
    $this->tickets->reply($ticket->fresh(), $this->client, 'Down again', false, TicketSource::Portal);

    $this->post($button)->assertNoContent();
    expect($ticket->fresh()->acknowledged_at)->toBeNull();
});

it('stops when someone starts working on it', function (Closure $work) {
    $ticket = ($this->file)();
    $work($this->tickets, $ticket, $this->boss);

    expect($ticket->fresh()->acknowledged_by_id)->toBe($this->boss->id)->and(PagerCall::current()->count())->toBe(0);
})->with([
    'replies' => fn ($tickets, $ticket, $boss) => $tickets->reply($ticket, $boss, 'On it', false, TicketSource::Staff),
    'writes a note' => fn ($tickets, $ticket, $boss) => $tickets->reply($ticket, $boss, 'Calling them', true, TicketSource::Staff),
    'takes it' => fn ($tickets, $ticket, $boss) => $tickets->assign($ticket, $boss, $boss),
    'changes its status' => fn ($tickets, $ticket, $boss) => $tickets->changeStatus($ticket, TicketStatus::InProgress, $boss),
    'says so' => fn ($tickets, $ticket, $boss) => $tickets->acknowledge($ticket, $boss),
]);

it('keeps ringing when only the company or LibreNMS does something', function () {
    $ticket = ($this->file)();
    $this->tickets->reply($ticket, $this->client, 'Hello?', false, TicketSource::Portal);
    $this->tickets->reply($ticket, null, 'LibreNMS: new alert', false, TicketSource::LibreNms);

    expect($ticket->fresh()->acknowledged_at)->toBeNull()->and(PagerCall::current()->count())->toBe(1);
    $this->tickets->acknowledge($ticket, $this->client);
})->throws(AuthorizationException::class);

it('stops by itself when the problem clears, and rings again if it comes back', function () {
    $ticket = ($this->file)();
    $this->tickets->changeStatus($ticket, TicketStatus::Resolved, null);
    expect(PagerCall::current()->count())->toBe(0);

    $this->travel(1)->minutes();
    $this->tickets->reply($ticket->fresh(), $this->client, 'Down again', false, TicketSource::Portal);
    expect($this->rang)->toHaveCount(2);
});

it('rings only for what is bad enough', function () {
    expect(config('support.pager.partial'))->toBeTrue();
    config(['support.pager.partial' => false]);

    foreach (['s2', 's3', 's4'] as $severity) {
        ($this->file)($severity);
    }
    expect($this->rang)->toBe([]);

    config(['support.pager.partial' => true]);
    // Already waiting when it was turned on.
    ($this->minutes)(1);
    expect($this->rang)->toHaveCount(1);
});

it('rings again when an acknowledged ticket gets worse', function () {
    $ticket = ($this->file)('s2');
    $this->tickets->acknowledge($ticket, $this->boss);
    $this->travel(1)->minutes();
    $this->tickets->updateDetails($ticket->fresh(), ['severity' => Severity::S1], $this->boss);

    expect($this->rang)->toHaveCount(2);
});

it('does not ring the person who logged it, or about tickets from before the pager', function () {
    Ticket::factory()->for($this->telco)->create(['severity' => 's1']);
    $ticket = ($this->file)('s1', $this->agent);
    ($this->minutes)(6);

    expect($this->rang)->toBe([])->and($ticket->fresh()->acknowledged_by_id)->toBe($this->agent->id);
});

it('goes straight to supervisors when the on-call person cannot be rung', function (Closure $break) {
    $break->call($this);
    ($this->file)();

    expect(PagerCall::where('rings', 1)->pluck('user_id')->all())->toBe([$this->boss->id]);
})->with([
    'not set up' => fn () => $this->agent->forceFill(['ntfy_topic' => null])->save(),
    'switched off' => fn () => $this->agent->forceFill(['is_active' => false])->save(),
    'refused' => fn () => $this->problem = fn (Request $r) => $r['topic'] === $this->agent->ntfy_topic ? Http::response([], 403) : null,
]);

it('tries again when ntfy is down, and never shows the secret topic', function () {
    $this->problem = fn (Request $r) => throw new ConnectionException("https://ntfy.sh/{$r['topic']}");
    $ticket = ($this->file)();

    expect(PagerCall::where('user_id', $this->agent->id)->sole())->rings->toBe(0)->error->toBe('Could not reach ntfy.');
    $this->actingAs($this->boss)->get("/admin/tickets/{$ticket->id}")->assertSee('Could not reach ntfy')->assertDontSee($this->agent->ntfy_topic);

    $this->problem = null;
    ($this->minutes)(1);
    expect($this->rang)->toContain($this->agent->ntfy_topic);
});

it('waits longer when the free limit is used up', function () {
    $tries = 0;
    $this->problem = function () use (&$tries) {
        $tries++;

        return Http::response(['error' => 'limit reached'], 429);
    };
    $this->boss->forceFill(['ntfy_topic' => null])->save();
    ($this->file)();
    ($this->minutes)(4);

    expect($tries)->toBe(1)->and(PagerCall::where('user_id', $this->agent->id)->sole()->error)->toContain('free limit');
});

it('gives up in the end', function () {
    ($this->file)();
    $this->travel(5)->hours();
    $this->artisan('tickets:ring');

    expect($this->rang)->toHaveCount(1);
});

it('leaves out the buttons while the app only runs on our own computer', function () {
    config(['app.url' => 'http://localhost:8000']);
    ($this->file)();

    Http::assertSent(fn (Request $r) => ! isset($r['actions']));
});

it('does nothing until it is set up', function () {
    config(['support.pager.enabled' => false]);
    ($this->file)();
    ($this->minutes)(6);

    Http::assertNothingSent();
});

it('has a button on the ticket', function () {
    $ticket = ($this->file)();
    $this->actingAs($this->boss)->get("/admin/tickets/{$ticket->id}")->assertSee('Nobody is on this yet')->assertSee("Ringing {$this->agent->name}");

    livewire(ViewTicket::class, ['record' => $ticket->id])->callAction('acknowledge')->assertActionHidden('acknowledge');
    expect($ticket->fresh()->acknowledged_by_id)->toBe($this->boss->id);
});

it('lets people set up and test their own phone', function () {
    $this->actingAs($admin = User::factory()->role(Role::Admin)->create());
    $press = fn (string $name) => livewire(StaffProfile::class)->callAction(TestAction::make($name)->schemaComponent('phone', schema: 'content'));
    livewire(PagerSettings::class)->assertSee("{$admin->name}: only web notifications");

    $press('setUpPhone');
    $topic = $admin->fresh()->ntfy_topic;
    expect($topic)->toStartWith('wais-')->and(DB::table('users')->find($admin->id)->ntfy_topic)->not->toContain($topic);
    $this->get('/admin/profile')->assertSee($topic)->assertSee("ntfy://ntfy.sh/{$topic}");
    livewire(PagerSettings::class)->assertSee("{$admin->name}: phone app (ntfy)");

    $press('ringPhone')->assertNotified('Your phone should ring now');
    expect($this->rang)->toBe([$topic]);

    $press('renewPhone');
    expect($admin->fresh()->ntfy_topic)->not->toBe($topic);
    $press('removePhone');
    expect($admin->fresh()->ntfy_topic)->toBeNull();
});

it('checks its settings', function () {
    $this->actingAs(User::factory()->role(Role::Admin)->create());

    livewire(PagerSettings::class)->fillForm(['services.ntfy.url' => 'http://127.0.0.1/x', 'support.pager.escalate_minutes' => 0, 'support.pager.give_up_hours' => 0])
        ->call('save')->assertHasFormErrors(['services.ntfy.url', 'support.pager.escalate_minutes', 'support.pager.give_up_hours']);

    livewire(PagerSettings::class)
        ->fillForm(['support.pager.audience' => 'team_and_on_call', 'support.pager.librenms' => 's1_only', 'support.pager.give_up_hours' => 2])
        ->call('save')->assertHasNoFormErrors();

    expect(config('support.pager.audience'))->toBe('team_and_on_call')
        ->and(config('support.pager.librenms'))->toBe('s1_only')
        ->and((int) config('support.pager.give_up_hours'))->toBe(2);
});

it('can also reach the ticket assignee and team right away', function () {
    $teammate = tap(User::factory()->role(Role::Agent)->create(), fn (User $u) => $u->forceFill(['ntfy_topic' => Ntfy::newTopic()])->save());
    $team = Team::create(['name' => 'Network']);
    $team->users()->attach($teammate);
    config(['support.pager.audience' => 'team_and_on_call', 'support.pager.escalate_minutes' => 60]);

    $ticket = ($this->file)();
    $ticket->update(['team_id' => $team->id]);
    $this->artisan('tickets:ring')->assertSuccessful();

    expect($this->rang)->toContain($this->agent->ntfy_topic, $teammate->ntfy_topic)
        ->and($this->rang)->not->toContain($this->boss->ntfy_topic);
});

it('filters automated LibreNMS alerts according to settings', function () {
    config(['support.pager.partial' => true, 'support.pager.librenms' => 's1_only']);

    $this->tickets->create(['telco_id' => $this->telco->id, 'subject' => 'Link down', 'description' => 'x', 'severity' => 's2'], TicketSource::LibreNms, null);
    expect($this->rang)->toBe([]);

    $this->tickets->create(['telco_id' => $this->telco->id, 'subject' => '5 devices down', 'description' => 'x', 'severity' => 's1'], TicketSource::LibreNms, null);
    expect($this->rang)->toHaveCount(1);

    config(['support.pager.librenms' => 'off']);
    $this->travel(20)->minutes();
    $this->tickets->create(['telco_id' => $this->telco->id, 'subject' => 'Another outage', 'description' => 'x', 'severity' => 's1'], TicketSource::LibreNms, null);
    expect($this->rang)->toHaveCount(1);
});

it('posts once to the team Telegram group and announces who acknowledged it', function () {
    $team = Team::create(['name' => 'NOC', 'telegram_chat_id' => '-100999888']);
    config(['services.telegram.bot_token' => '123:abc']);

    $telegramMessages = [];
    $this->problem = function (Request $request) use (&$telegramMessages) {
        if (str_contains($request->url(), 'api.telegram.org')) {
            $telegramMessages[] = $request->data();

            return Http::response(['ok' => true]);
        }

        return null;
    };

    $ticket = ($this->file)();
    $ticket->update(['team_id' => $team->id]);
    $this->artisan('tickets:ring')->assertSuccessful();
    ($this->minutes)(2);

    expect($telegramMessages)->toHaveCount(1)
        ->and($telegramMessages[0]['chat_id'])->toBe('-100999888')
        ->and($telegramMessages[0]['text'])->toContain($ticket->number, 'All down');

    $this->tickets->acknowledge($ticket->fresh(), $this->boss);

    expect($telegramMessages)->toHaveCount(2)
        ->and($telegramMessages[1]['chat_id'])->toBe('-100999888')
        ->and($telegramMessages[1]['text'])->toContain("{$this->boss->name} is on it", $ticket->number);
});
