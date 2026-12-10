<?php

use App\Enums\ChangeStatus;
use App\Enums\CloseReason;
use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\AssetResource;
use App\Filament\Admin\Resources\AssetResource\Pages\ListAssets;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\HistoryRelationManager;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket;
use App\Filament\Portal\Resources\TicketResource as PortalTicketResource;
use App\Livewire\HistoryLog;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\LibrenmsConnection;
use App\Models\MaintenanceWindow;
use App\Models\MonitorAlert;
use App\Models\Outage;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\History;
use App\Services\Tickets\TicketService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->withContacts()->create();
    $this->agent = User::factory()->create();
    $this->device = fn (string $name, ?Telco $telco = null) => Asset::create(['telco_id' => ($telco ?? $this->telco)->id, 'name' => $name, 'os' => 'routeros']);
    $this->router = ($this->device)('core-router');
    $this->ticket = fn (array $with = []) => Ticket::factory()->for($this->telco)->create(['asset_id' => $this->router->id, ...$with]);
    $this->alert = function (array $with = []) {
        $connection = LibrenmsConnection::firstOrCreate(['telco_id' => $this->telco->id], ['base_url' => 'https://nms.test', 'api_token' => 'x']);

        return MonitorAlert::create(['telco_id' => $this->telco->id, 'librenms_connection_id' => $connection->id, 'asset_id' => $this->router->id, 'external_id' => 1, 'device_id' => 1, 'rule_id' => 1,
            'rule_name' => 'Device down', 'severity' => 'critical', 'raised_at' => now()->subHour(), 'last_seen_at' => now(), ...$with]);
    };
    $this->titles = fn (Telco|Asset $for, array $filters = []) => collect(app(History::class)->page($for, $filters)->items())
        ->map(fn (array $e) => $e['record']->subject ?? $e['record']->title ?? $e['record']->rule_name)->all();
});

it('lists everything that happened to a company, newest first', function () {
    $outage = Outage::factory()->create(['title' => 'Core outage', 'created_at' => now()->subDays(2)]);
    $ticket = ($this->ticket)(['subject' => 'Users offline', 'created_at' => now()->subDays(3), 'outage_id' => $outage->id]);
    ($this->alert)(['raised_at' => now()->subDay(), 'ticket_id' => $ticket->id]);
    ChangeRequest::factory()->create(['telco_id' => $this->telco->id, 'ticket_id' => $ticket->id, 'title' => 'Upgrade RouterOS', 'status' => ChangeStatus::Approved, 'starts_at' => null, 'decided_at' => now()->subHours(5)]);
    MaintenanceWindow::create(['telco_id' => $this->telco->id, 'title' => 'Power work', 'starts_at' => now()->subHours(2), 'ends_at' => now()]);

    expect(($this->titles)($this->telco))->toBe(['Power work', 'Upgrade RouterOS', 'Device down', 'Core outage', 'Users offline'])
        ->and(($this->titles)($this->router))->toBe(['Upgrade RouterOS', 'Device down', 'Core outage', 'Users offline']);
});

it('leaves out planned work, merged tickets and changes nobody approved', function () {
    $kept = ($this->ticket)(['subject' => 'Kept']);
    ($this->ticket)(['merged_into_id' => $kept->id]);
    ChangeRequest::factory()->create(['telco_id' => $this->telco->id, 'ticket_id' => $kept->id, 'status' => ChangeStatus::Rejected]);
    ChangeRequest::factory()->create(['telco_id' => $this->telco->id, 'ticket_id' => $kept->id, 'status' => ChangeStatus::Approved, 'starts_at' => now()->addDay()]);
    MaintenanceWindow::create(['telco_id' => $this->telco->id, 'title' => 'Next week', 'starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHour()]);

    expect(($this->titles)($this->telco))->toBe(['Kept']);
});

it('never mixes companies or devices', function () {
    $other = Telco::factory()->create();
    ($this->ticket)(['subject' => 'Ours']);
    ($this->ticket)(['subject' => 'Our other device', 'asset_id' => ($this->device)('edge')->id]);
    Ticket::factory()->for($other)->create(['subject' => 'Theirs', 'asset_id' => ($this->device)('core-router', $other)->id]);

    expect(($this->titles)($this->router))->toBe(['Ours'])
        ->and(($this->titles)($this->telco))->toEqualCanonicalizing(['Ours', 'Our other device'])
        ->and(($this->titles)($other))->toBe(['Theirs']);
});

it('filters by kind, words and the dates staff see', function () {
    // 1 AM on the 2nd in Manila is still the 1st in UTC.
    ($this->ticket)(['subject' => 'Just after midnight', 'created_at' => '2026-03-01 17:00:00', 'resolution' => 'Replaced the RADIUS certificate']);
    ($this->ticket)(['subject' => 'Just before midnight', 'created_at' => '2026-03-01 15:00:00', 'asset_id' => ($this->device)('billing-vm')->id]);
    ($this->alert)();

    expect(($this->titles)($this->telco, ['kind' => 'alert']))->toBe(['Device down'])
        ->and(($this->titles)($this->telco, ['search' => 'radius cert']))->toBe(['Just after midnight'])
        ->and(($this->titles)($this->telco, ['search' => 'billing-vm']))->toBe(['Just before midnight'])
        ->and(($this->titles)($this->telco, ['from' => '2026-03-02', 'until' => '2026-03-02']))->toBe(['Just after midnight'])
        ->and(($this->titles)($this->telco, ['until' => '2026-03-01']))->toBe(['Just before midnight'])
        ->and(($this->titles)($this->telco, ['kind' => 'nonsense', 'from' => 'nonsense']))->toHaveCount(3);
});

it('sums up a device, counting overlapping alerts once', function () {
    $this->freezeSecond();
    ($this->alert)(['raised_at' => now()->subMinutes(100), 'cleared_at' => now()->subMinutes(40)]);
    ($this->alert)(['raised_at' => now()->subMinutes(90), 'cleared_at' => now()->subMinutes(80)]);
    ($this->alert)(['raised_at' => now()->subMinutes(50), 'cleared_at' => now()->subMinutes(30)]);
    ($this->alert)(['raised_at' => now()->subMinutes(10), 'severity' => 'warning', 'rule_name' => 'Disk almost full']);
    ($this->ticket)(['created_at' => now()->subYears(2)]);

    expect(app(History::class)->deviceSummary($this->router))
        ->toMatchArray(['tickets' => 0, 'alerts' => 4, 'minutes' => 70, 'common' => 'Device down (3)'])
        ->last->equalTo(now()->subMinutes(10))->toBeTrue();
});

it('records what fixed a ticket when it is resolved', function () {
    $ticket = ($this->ticket)();

    $this->actingAs($this->agent);
    livewire(ViewTicket::class, ['record' => $ticket->id])
        ->callAction('status', ['status' => TicketStatus::Resolved->value, 'close_reason' => CloseReason::Fixed->value, 'resolution' => 'Restarted RADIUS'])
        ->assertHasNoActionErrors()
        ->assertSee('Restarted RADIUS');

    expect($ticket->refresh())->resolution->toBe('Restarted RADIUS')->status->toBe(TicketStatus::Resolved);
});

it('keeps the fix when a ticket reopens, and lets staff correct it', function () {
    $ticket = ($this->ticket)(['status' => TicketStatus::Resolved, 'resolution' => 'Rebooted it']);
    $service = app(TicketService::class);

    $service->changeStatus($ticket, TicketStatus::Open, $this->agent);
    expect($ticket->refresh()->resolution)->toBe('Rebooted it');

    $service->updateDetails($ticket, ['resolution' => 'Replaced the disk'], $this->agent);
    expect($ticket->refresh()->resolution)->toBe('Replaced the disk');
});

it('never shows the fix to the company', function () {
    $ticket = ($this->ticket)(['status' => TicketStatus::Resolved, 'resolution' => 'Their admin broke it']);
    Filament::setCurrentPanel('portal');

    $this->actingAs(User::factory()->forTelco($this->telco, Role::TelcoManager)->create())
        ->get(PortalTicketResource::getUrl('view', ['record' => $ticket], panel: 'portal'))
        ->assertOk()->assertDontSee('Their admin broke it');

    expect($ticket->toArray())->not->toHaveKey('resolution');
});

it('shows past problems and their fixes beside a new ticket', function () {
    ($this->ticket)(['subject' => 'PPPoE failed in March', 'status' => TicketStatus::Resolved, 'resolution' => 'RADIUS secret was wrong']);
    $now = ($this->ticket)(['subject' => 'PPPoE failed again']);

    $this->actingAs($this->agent);
    livewire(ViewTicket::class, ['record' => $now->id])->assertSee('PPPoE failed in March')->assertSee('RADIUS secret was wrong');
});

it('shows staff the device list, device page and company history', function () {
    ($this->ticket)(['subject' => 'Router rebooted']);
    $gone = ($this->device)('old-router');
    $gone->update(['archived_at' => now()]);
    $this->actingAs($this->agent);

    livewire(ListAssets::class)->assertCanSeeTableRecords([$this->router])->assertCanNotSeeTableRecords([$gone])
        ->removeTableFilter('archived')->assertCanSeeTableRecords([$gone]);
    $this->get(AssetResource::getUrl('view', ['record' => $this->router]))->assertOk()->assertSee('Router rebooted');
    $this->get(AssetResource::getUrl('view', ['record' => $gone]))->assertOk()->assertSee('No problems recorded yet');
    livewire(HistoryRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])->assertSee('Router rebooted');
});

it('searches and pages through the log on screen', function () {
    Ticket::factory()->for($this->telco)->count(16)->create(['subject' => 'Slow internet']);
    ($this->ticket)(['subject' => 'Oldest one', 'created_at' => now()->subYear()]);
    $this->actingAs($this->agent);

    livewire(HistoryLog::class, ['record' => $this->telco])
        ->assertDontSee('Oldest one')
        ->call('gotoPage', 2)->assertSee('Oldest one')
        ->set('search', 'slow')->assertSee('Slow internet')->assertDontSee('Oldest one')
        ->set('search', 'zzz')->assertSee('Nothing matches')
        ->call('clear')->assertSee('Slow internet');
});

it('keeps company users out of the history', function () {
    $this->actingAs(User::factory()->forTelco($this->telco, Role::TelcoManager)->create());

    livewire(HistoryLog::class, ['record' => $this->telco])->assertForbidden();
    $this->get('/admin/devices')->assertForbidden();
    $this->get("/admin/devices/{$this->router->id}")->assertForbidden();
});
