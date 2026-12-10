<?php

use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketStatus;
use App\Filament\Admin\Pages\MorningBriefing;
use App\Jobs\WriteMorningBriefing;
use App\Models\Asset;
use App\Models\Holiday;
use App\Models\LibrenmsConnection;
use App\Models\MonitorAlert;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\MorningBriefingNotice;
use App\Services\Ai\Briefing;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    config(['app.require_staff_mfa' => false, 'services.ai.enabled' => true, 'services.ai.key' => 'sk-test', 'support.briefing.at' => '07:30']);
    Filament::setCurrentPanel('admin');
    // A Wednesday morning in Manila.
    $this->travelTo(CarbonImmutable::parse('2026-12-09 07:30', 'Asia/Manila'));
    $this->telco = Telco::factory()->create(['name' => 'Bits Fiber']);
    $this->kent = User::factory()->role(Role::Agent)->create(['name' => 'Kent Rato', 'morning_briefing' => true]);
    $this->mine = Ticket::factory()->for($this->telco)->create(['subject' => 'BGP flapping on core', 'assignee_id' => $this->kent->id, 'status' => TicketStatus::InProgress, 'severity' => Severity::S2, 'resolve_due_at' => now()->subHour()]);
    Ticket::factory()->for($this->telco)->create(['subject' => 'Slow DNS', 'assignee_id' => null]);
    $router = Asset::create(['telco_id' => $this->telco->id, 'name' => 'core-router', 'os' => 'routeros', 'is_up' => false]);
    $connection = LibrenmsConnection::create(['telco_id' => $this->telco->id, 'base_url' => 'https://nms.test', 'api_token' => 'x', 'is_enabled' => true]);
    MonitorAlert::create(['telco_id' => $this->telco->id, 'librenms_connection_id' => $connection->id, 'asset_id' => $router->id, 'external_id' => 1, 'device_id' => 1, 'rule_id' => 1,
        'rule_name' => 'Device down', 'severity' => 'critical', 'open_key' => '1:1:1', 'raised_at' => now()->subHours(3), 'last_seen_at' => now()]);
    $this->answer = fn () => Http::fake(['*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode([
        'headline' => 'core-router at Bits Fiber is down', 'summary' => 'One device is down.', 'todo' => ['Check core-router'], 'watch' => [],
    ])]]]])]);
});

it('gathers each person\'s tickets, the network and what changed since the last working morning', function () {
    $facts = app(Briefing::class)->facts($this->kent);

    expect($facts['since'])->toBe('Tuesday 7:30 AM')
        ->and($facts['mine']['open_tickets'][0])->toMatchArray(['ticket' => $this->mine->number, 'subject' => 'BGP flapping on core', 'late' => true])
        ->and($facts['tickets']['late_count'])->toBe(1)->and($facts['tickets']['unassigned'][0]['subject'])->toBe('Slow DNS')
        ->and($facts['network']['devices_down'][0])->toMatchArray(['device' => 'core-router', 'company' => 'Bits Fiber'])
        ->and($facts['network']['open_alerts_count'])->toBe(1)->and($facts['network']['alerts_raised_since'])->toBe(1)
        ->and($facts['network']['new_devices_since'])->toBe(['core-router (Bits Fiber)'])
        ->and($facts)->not->toHaveKey('billing')
        ->and(app(Briefing::class)->facts(User::factory()->role(Role::Admin)->create()))->toHaveKey('billing');

    // Monday's covers the weekend.
    expect(Briefing::since(CarbonImmutable::parse('2026-12-14 07:30', 'Asia/Manila'))->toDateString())->toBe('2026-12-11');
});

it('has the AI write it, without anyone\'s name, and sends it', function () {
    ($this->answer)();

    (new WriteMorningBriefing($this->kent))->handle(app(Briefing::class));

    Http::assertSent(fn (Request $request) => str_contains($request['messages'][1]['content'], 'BGP flapping on core')
        && ! str_contains($request['messages'][1]['content'], 'Kent') && ! str_contains($request['messages'][1]['content'], '_id'));
    Notification::assertSentTo($this->kent, MorningBriefingNotice::class, function (MorningBriefingNotice $notice) {
        $mail = $notice->toMail($this->kent)->render();

        return in_array('mail', $notice->via($this->kent)) && str_contains($mail, 'Good morning, Kent') && str_contains($mail, 'core-router at Bits Fiber is down')
            && str_contains($mail, 'Check core-router') && str_contains($mail, 'BGP flapping on core');
    });
});

it('still sends the facts when the AI fails or is off', function () {
    Http::fake(['*' => Http::response([], 429)]);

    $briefing = app(Briefing::class)->for($this->kent, fresh: true);
    expect($briefing)->by_ai->toBeFalse()->ai_error->toContain('too many requests');

    $notice = new MorningBriefingNotice($briefing);
    expect($notice->toMail($this->kent)->subject)->toBe('Your morning briefing: 1 of your tickets open, 1 late, 1 device down, 1 open alert')
        ->and((string) $notice->toMail($this->kent)->render())->toContain('BGP flapping on core');
});

it('goes on working days to those who turned it on', function () {
    Queue::fake();
    User::factory()->role(Role::Agent)->create();
    User::factory()->role(Role::Agent)->create(['morning_briefing' => true, 'is_active' => false]);

    $this->artisan('briefing:send')->assertSuccessful();
    Queue::assertPushed(WriteMorningBriefing::class, 1);
    Queue::assertPushed(WriteMorningBriefing::class, fn ($job) => $job->user->is($this->kent));

    Holiday::create(['date' => '2026-12-09', 'name' => 'Feast day']);
    $this->artisan('briefing:send');
    $this->travelTo(CarbonImmutable::parse('2026-12-12 07:30', 'Asia/Manila'));
    $this->artisan('briefing:send');
    Queue::assertPushed(WriteMorningBriefing::class, 1);
});

it('lets each person preview it and turn it on or off', function () {
    ($this->answer)();
    $ana = User::factory()->role(Role::Supervisor)->create();
    $this->actingAs($ana);

    livewire(MorningBriefing::class)->assertSee('Not written yet today')
        ->callAction('write')->assertSee('core-router at Bits Fiber is down')->assertSee('BGP flapping on core')
        ->callAction('turnOn');
    expect($ana->fresh()->morning_briefing)->toBeTrue();

    livewire(MorningBriefing::class)->callAction('turnOff');
    expect($ana->fresh()->morning_briefing)->toBeFalse();

    $this->actingAs(User::factory()->forTelco($this->telco, Role::TelcoManager)->create())->get(MorningBriefing::getUrl())->assertForbidden();
});
