<?php

use App\Enums\CloseReason;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\TicketsRelationManager;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket;
use App\Livewire\CompanyTimeline;
use App\Livewire\TicketTimeline;
use App\Models\Asset;
use App\Models\LibrenmsConnection;
use App\Models\MaintenanceWindow;
use App\Models\MonitorAlert;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->withContacts()->create();
    $this->otherTelco = Telco::factory()->create();
    $this->agent = User::factory()->create();
    $this->router = Asset::create(['telco_id' => $this->telco->id, 'name' => 'core-router', 'os' => 'routeros']);
    $this->connection = LibrenmsConnection::create(['telco_id' => $this->telco->id, 'base_url' => 'https://nms.test', 'api_token' => 'x']);
});

it('shows alerts, recoveries, tickets, resolutions and maintenance on the company timeline', function () {
    $this->actingAs($this->agent);

    $ticket = Ticket::factory()->for($this->telco)->create([
        'asset_id' => $this->router->id,
        'subject' => 'Link Down on core',
        'status' => TicketStatus::Resolved,
        'close_reason' => CloseReason::Recovered,
        'created_at' => now()->subHours(5),
        'resolved_at' => now()->subHours(4),
    ]);

    MonitorAlert::create([
        'telco_id' => $this->telco->id,
        'librenms_connection_id' => $this->connection->id,
        'asset_id' => $this->router->id,
        'ticket_id' => $ticket->id,
        'external_id' => 1,
        'device_id' => 1,
        'rule_id' => 1,
        'rule_name' => 'Link Down',
        'severity' => 'critical',
        'raised_at' => now()->subHours(6),
        'last_seen_at' => now()->subHours(4),
        'cleared_at' => now()->subHours(4),
    ]);

    MaintenanceWindow::create([
        'telco_id' => $this->telco->id,
        'title' => 'Fiber splice',
        'starts_at' => now()->subHours(2),
        'ends_at' => now()->subHour(),
    ]);

    // Events from another company must not leak into this timeline.
    Ticket::factory()->for($this->otherTelco)->create(['subject' => 'Other company ticket', 'created_at' => now()->subHours(3)]);

    $component = livewire(CompanyTimeline::class, ['record' => $this->telco]);
    $events = collect($component->viewData('events'));

    expect($events->pluck('kind')->all())->toEqualCanonicalizing(['alert', 'recovered', 'ticket', 'resolved', 'maintenance'])
        ->and($events->pluck('title')->implode(' '))->not->toContain('Other company ticket');
});

it('switches ranges and pans backwards in time', function () {
    $this->actingAs($this->agent);

    Ticket::factory()->for($this->telco)->create([
        'subject' => 'Old ticket',
        'status' => TicketStatus::Resolved,
        'created_at' => now()->subDays(10),
        'resolved_at' => now()->subDays(9),
    ]);
    Ticket::factory()->for($this->telco)->create(['subject' => 'Recent ticket', 'created_at' => now()->subHours(2)]);

    $component = livewire(CompanyTimeline::class, ['record' => $this->telco])
        ->call('setRange', '24h');

    expect(collect($component->viewData('events'))->pluck('title')->implode(' '))
        ->toContain('Recent ticket')
        ->not->toContain('Old ticket');

    $component->call('setRange', '30d');
    expect(collect($component->viewData('events'))->pluck('title')->implode(' '))
        ->toContain('Old ticket')
        ->toContain('Recent ticket');

    $component->call('setRange', '24h')->call('pan', 1)->assertSet('shift', 1)
        ->call('resetWindow')->assertSet('shift', 0);
});

it('mounts on the company tickets tab and blocks non-staff users', function () {
    $this->actingAs($this->agent);
    livewire(TicketsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])
        ->assertSee('Activity timeline');

    $customer = User::factory()->forTelco($this->telco)->create();
    $this->actingAs($customer);
    livewire(CompanyTimeline::class, ['record' => $this->telco])->assertForbidden();
});

it('builds a grouped vertical timeline for a ticket and blocks non-staff users', function () {
    $this->actingAs($this->agent);

    $ticket = Ticket::factory()->for($this->telco)->create([
        'asset_id' => $this->router->id,
        'subject' => 'Link Down burst',
        'created_at' => now()->subHours(2),
    ]);

    foreach ([1, 2] as $ext) {
        MonitorAlert::create([
            'telco_id' => $this->telco->id,
            'librenms_connection_id' => $this->connection->id,
            'asset_id' => $this->router->id,
            'ticket_id' => $ticket->id,
            'external_id' => $ext,
            'device_id' => 1,
            'rule_id' => 1,
            'rule_name' => 'Link Down',
            'severity' => 'critical',
            'raised_at' => now()->subHours(2)->subMinutes(5),
            'last_seen_at' => now()->subHour(),
            'cleared_at' => $ext === 1 ? now()->subHour() : null,
        ]);
    }

    $component = livewire(TicketTimeline::class, ['record' => $ticket]);
    $entries = collect($component->viewData('entries'));

    expect($entries->pluck('badge')->all())->toBe(['2 Alerts', 'Opened', 'Recovered'])
        ->and($entries->first()['items'])->toHaveCount(2)
        ->and($entries[1]['gap'])->toBe('+5 min');

    livewire(ViewTicket::class, ['record' => $ticket->getRouteKey()])->assertSee('Timeline');

    $customer = User::factory()->forTelco($this->telco)->create();
    $this->actingAs($customer);
    livewire(TicketTimeline::class, ['record' => $ticket])->assertForbidden();
});

it('shows possibly related tickets and down alerts around the same time', function () {
    $this->actingAs($this->agent);

    $otherDevice = Asset::create(['telco_id' => $this->telco->id, 'name' => 'edge-switch', 'os' => 'routeros']);
    $at = now()->subHours(2);

    $ticket = Ticket::factory()->for($this->telco)->create(['asset_id' => $this->router->id, 'subject' => 'Core link down', 'created_at' => $at]);
    $nearby = Ticket::factory()->for($this->telco)->create(['subject' => 'Distribution link down', 'created_at' => $at->copy()->addMinutes(2)]);
    Ticket::factory()->for($this->telco)->create(['subject' => 'Unrelated yesterday', 'created_at' => $at->copy()->subDay()]);
    Ticket::factory()->for($this->otherTelco)->create(['subject' => 'Other company down', 'created_at' => $at]);

    MonitorAlert::create([
        'telco_id' => $this->telco->id,
        'librenms_connection_id' => $this->connection->id,
        'asset_id' => $otherDevice->id,
        'external_id' => 99,
        'device_id' => 99,
        'rule_id' => 1,
        'rule_name' => 'Port down',
        'severity' => 'warning',
        'raised_at' => $at->copy()->addMinutes(4),
        'last_seen_at' => now(),
    ]);

    $component = livewire(TicketTimeline::class, ['record' => $ticket]);

    expect(collect($component->viewData('relatedTickets'))->pluck('number')->all())->toBe([$nearby->number])
        ->and(collect($component->viewData('relatedAlerts'))->pluck('device')->all())->toBe(['edge-switch']);

    $component->assertSee('Possibly related around the same time')
        ->assertSee($nearby->number)
        ->assertSee('edge-switch');
});

it('stops dismissed alert bars at dismissed_at instead of showing still open', function () {
    $this->actingAs($this->agent);

    $raised = now()->startOfSecond()->subHours(5);
    $dismissed = now()->startOfSecond()->subHours(4);

    MonitorAlert::create([
        'telco_id' => $this->telco->id,
        'librenms_connection_id' => $this->connection->id,
        'asset_id' => $this->router->id,
        'external_id' => 55,
        'device_id' => 55,
        'rule_id' => 1,
        'rule_name' => 'Link Down',
        'severity' => 'critical',
        'raised_at' => $raised,
        'last_seen_at' => now(),
        'dismissed_at' => $dismissed,
    ]);

    $event = collect(livewire(CompanyTimeline::class, ['record' => $this->telco])->viewData('events'))->sole();

    expect($event['ongoing'])->toBeFalse()
        ->and($event['endMs'])->toBe($dismissed->getTimestampMs())
        ->and($event['meta'])->toContain('Dismissed after');
});
