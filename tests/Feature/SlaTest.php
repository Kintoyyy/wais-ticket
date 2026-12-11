<?php

use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\Holiday;
use App\Models\OnCallShift;
use App\Models\SlaTarget;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Notifications\TicketAlert;
use App\Services\Support\SlaClock;
use App\Services\Tickets\TicketService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    // Monday 9 AM in Manila.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00', 'Asia/Manila'));
    SlaTarget::create(['severity' => 's2', 'response_minutes' => 60, 'resolve_minutes' => 240]);
    SlaTarget::create(['severity' => 's4', 'response_minutes' => 60, 'resolve_minutes' => 600, 'business_hours' => true]);
    $this->telco = Telco::factory()->create();
    $this->client = User::factory()->forTelco($this->telco)->create();
    $this->agent = User::factory()->create();
    $this->boss = User::factory()->role(Role::Supervisor)->create();
    $this->tickets = app(TicketService::class);
    $this->file = fn (string $severity = 's2'): Ticket => tap($this->tickets->create(['subject' => 'x', 'description' => 'x', 'severity' => $severity], TicketSource::Portal, $this->client), fn (Ticket $t) => $t->update(['assignee_id' => $this->agent->id]));
    $this->manila = fn (string $time) => CarbonImmutable::parse($time, 'Asia/Manila');
    $this->alerts = fn (User $user) => Notification::sent($user, StaffAlert::class)->pluck('title')->map(fn ($t) => str($t)->before(':')->value())->all();
});

it('sets due times around the clock or in working hours', function (string $severity, string $response, string $resolve) {
    $ticket = ($this->file)($severity)->fresh();

    expect($ticket->response_due_at->eq(($this->manila)($response)))->toBeTrue()
        ->and($ticket->resolve_due_at->eq(($this->manila)($resolve)))->toBeTrue();
})->with([
    'always' => ['s2', '2026-12-07 10:00', '2026-12-07 13:00'],
    // Eight hours left on Monday, then two on Tuesday.
    'working hours' => ['s4', '2026-12-07 10:00', '2026-12-08 10:00'],
]);

it('skips weekends and holidays', function () {
    Holiday::create(['date' => '2026-12-14', 'name' => 'Holiday']);

    $due = app(SlaClock::class)->add(($this->manila)('2026-12-11 16:00'), 2 * 3600, true);

    // One hour on Friday, then Monday is off, so it finishes on Tuesday.
    expect($due->eq(($this->manila)('2026-12-15 09:00')))->toBeTrue();
});

it('uses a company\'s own target over the default', function () {
    SlaTarget::create(['telco_id' => $this->telco->id, 'severity' => 's2', 'response_minutes' => 5, 'resolve_minutes' => 10]);

    expect(($this->file)()->fresh()->resolve_due_at->eq(($this->manila)('2026-12-07 09:10')))->toBeTrue();
});

it('stops the clock while the company has the ball', function () {
    $ticket = ($this->file)();
    $this->travel(30)->minutes();
    $this->tickets->changeStatus($ticket, TicketStatus::WaitingTelco, $this->agent);
    $this->travel(10)->hours();
    $this->artisan('tickets:check-sla');
    Notification::assertNotSentTo($this->agent, StaffAlert::class);

    $this->tickets->changeStatus($ticket, TicketStatus::Open, $this->agent);

    expect($ticket->fresh()->resolve_due_at->eq(($this->manila)('2026-12-07 23:00')))->toBeTrue();
});

it('keeps counting while we wait on a vendor', function () {
    $ticket = ($this->file)();
    $this->tickets->changeStatus($ticket, TicketStatus::WaitingVendor, $this->agent);
    $this->travel(5)->hours();

    expect(Ticket::late()->pluck('id')->all())->toBe([$ticket->id]);
});

it('recalculates when the severity changes', function () {
    $ticket = ($this->file)('s4');

    $this->tickets->updateDetails($ticket, ['severity' => 's2'], $this->agent);

    expect($ticket->fresh()->resolve_due_at->eq(($this->manila)('2026-12-07 13:00')))->toBeTrue();
});

it('warns, then escalates, and tells nobody twice', function () {
    $ticket = ($this->file)('s4');
    $this->travel(50)->minutes();
    $this->artisan('tickets:check-sla');
    $this->artisan('tickets:check-sla');
    expect(($this->alerts)($this->agent))->toBe(['Reply due soon'])->and(($this->alerts)($this->boss))->toBe([]);

    $this->travel(20)->minutes();
    $this->artisan('tickets:check-sla');
    $this->artisan('tickets:check-sla');

    expect(($this->alerts)($this->agent))->toBe(['Reply due soon', 'Late'])->and(($this->alerts)($this->boss))->toBe(['Late']);
});

it('keeps raising an urgent ticket nobody answers, then stops once someone does', function () {
    $ticket = ($this->file)();

    foreach (range(1, 9) as $n) {
        $this->travel(15)->minutes();
        $this->artisan('tickets:check-sla');
    }
    $raised = fn () => count(array_keys(($this->alerts)($this->boss), 'Still no reply'));
    expect($raised())->toBe(4);

    $this->tickets->reply($ticket, $this->agent, 'On it', false, TicketSource::Staff);
    $this->travel(15)->minutes();
    $this->artisan('tickets:check-sla');

    expect($raised())->toBe(4);
});

it('tells whoever is on call about a total outage, or supervisors when nobody is', function (bool $covered) {
    $night = User::factory()->create();
    OnCallShift::create(['user_id' => $night->id, 'starts_at' => now()->subHour(), 'ends_at' => $covered ? now()->addHour() : now()->subMinute()]);

    ($this->file)(Severity::S1->value);

    $covered ? Notification::assertSentTo($night, TicketAlert::class) : Notification::assertNotSentTo($night, TicketAlert::class);
    Notification::assertSentTo($this->boss, TicketAlert::class);
})->with([true, false]);

it('logs time, for our staff only', function () {
    $ticket = ($this->file)();

    $this->tickets->logTime($ticket, 45, 'Checked RADIUS', $this->agent);

    expect((int) $ticket->timeEntries()->sum('minutes'))->toBe(45)
        ->and(fn () => $this->tickets->logTime($ticket, 5, null, $this->client))->toThrow(AuthorizationException::class);
});

it('lets the company rate finished work, and flags a low rating', function () {
    $ticket = ($this->file)();
    expect(fn () => $this->tickets->rate($ticket, 5, null, $this->client))->toThrow(AuthorizationException::class);
    $this->tickets->changeStatus($ticket, TicketStatus::Resolved, $this->agent);

    $this->tickets->rate($ticket, 2, 'Too slow', $this->client);

    expect($ticket->fresh())->rating->toBe(2)->rating_comment->toBe('Too slow')
        ->and(($this->alerts)($this->boss))->toContain('Low rating');
    $stranger = User::factory()->forTelco(Telco::factory()->create())->create();
    expect(fn () => $this->tickets->rate($ticket, 1, null, $stranger))->toThrow(AuthorizationException::class);
});

it('emails only actual SLA breaches, not early warnings or repeat nudges', function () {
    config(['support.urgent_emails' => true]);
    $ticket = ($this->file)('s2');

    // Warning at 75% (45m of 60m) -> bell/Telegram only, no email.
    $this->travel(50)->minutes();
    $this->artisan('tickets:check-sla');

    $warning = Notification::sent($this->agent, StaffAlert::class)->last();
    expect($warning->title)->toStartWith('Reply due soon')
        ->and($warning->via($this->agent))->not->toContain('mail');

    // Breach at 65m -> emails once, threaded to the ticket.
    $this->travel(15)->minutes();
    $this->artisan('tickets:check-sla');

    $late = Notification::sent($this->boss, StaffAlert::class)->last();
    $mail = $late->toMail($this->boss);
    $html = (string) $mail->render();
    expect($late->title)->toStartWith('Late')
        ->and($late->via($this->boss))->toContain('mail')
        ->and($mail->subject)->toBe("[{$ticket->number}] {$ticket->subject}")
        ->and($html)->toContain('Reply was due')
        ->and($html)->toContain($ticket->telco->name)
        ->and($html)->toContain('Details');

    // Repeat nudge 15m later -> bell/Telegram only, no second email.
    $this->travel(15)->minutes();
    $this->artisan('tickets:check-sla');

    $repeat = Notification::sent($this->boss, StaffAlert::class)->last();
    expect($repeat->title)->toStartWith('Still no reply')
        ->and($repeat->via($this->boss))->not->toContain('mail');
});

it('stops response SLA alerts once a LibreNMS ticket is acknowledged', function () {
    $ticket = $this->tickets->create([
        'telco_id' => $this->telco->id,
        'subject' => 'gran-udsw1: Link Down',
        'description' => 'LibreNMS alert',
        'severity' => Severity::S2->value,
    ], TicketSource::LibreNms, null);
    $ticket->update(['assignee_id' => $this->agent->id]);

    $this->tickets->acknowledge($ticket, $this->agent);

    $this->travel(70)->minutes();
    $this->artisan('tickets:check-sla');

    expect(($this->alerts)($this->agent))->toBe([])
        ->and(($this->alerts)($this->boss))->toBe([]);
});
