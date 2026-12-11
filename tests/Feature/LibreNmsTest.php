<?php

use App\Enums\CloseReason;
use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\AssetResource\Pages\ListAssets;
use App\Filament\Admin\Resources\MonitorAlertResource\Pages\ListMonitorAlerts;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\AlertsRelationManager;
use App\Jobs\PollLibreNmsAlerts;
use App\Jobs\SyncLibreNmsDevices;
use App\Models\Asset;
use App\Models\IssueType;
use App\Models\LibrenmsConnection;
use App\Models\MonitorAlert;
use App\Models\Site;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\MonitoringDown;
use App\Notifications\TicketAlert;
use App\Services\LibreNms\AlertTicketService;
use App\Services\LibreNms\Fault;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use App\Services\Tickets\TicketService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

/** A pretend LibreNMS server whose state each test can change. */
class FakeLibreNms
{
    public array $alerts = [];

    public array $devices = [];

    public ?int $failWith = null;

    public bool $legacyOnly = false;

    /** @var array{lat: mixed, lng: mixed} */
    public array $where = ['lat' => 10.3, 'lng' => 123.9];

    public function answer(Request $request)
    {
        $path = str_replace('/api/v0/', '', parse_url($request->url(), PHP_URL_PATH));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $ok = fn (array $body) => Http::response(['status' => 'ok', ...$body]);

        return match (true) {
            $this->failWith !== null => Http::response('', $this->failWith, ['Location' => 'https://evil.test']),
            $this->legacyOnly && ! $request->hasHeader('X-Auth-Token') => Http::response(['message' => 'Unauthenticated.'], 401),
            $path === 'faults', $path === 'alerts' => $ok(['alerts' => array_values(array_filter($this->alerts, fn ($a) => $a['state'] == $query['state']))]),
            $path === 'rules' => $ok(['rules' => [['id' => 1, 'name' => 'Device down', 'severity' => 'critical'], ['id' => 2, 'name' => 'High CPU', 'severity' => 'warning']]]),
            $path === 'devices' => $ok(['devices' => $this->devices]),
            $path === 'resources/locations' => $ok(['locations' => [['id' => 7, 'location' => 'Main POP', ...$this->where]]]),
            default => Http::response('', 404),
        };
    }

    public function device(int $id, string $os = 'routeros', ?int $parent = null): static
    {
        $this->devices[$id] = ['device_id' => $id, 'hostname' => "host{$id}", 'sysName' => "router{$id}", 'ip' => "10.0.0.{$id}",
            'os' => $os, 'status' => 1, 'location_id' => 7, 'dependency_parent_id' => $parent];

        return $this;
    }

    public function raise(int $device, int $rule = 1, int $state = 1): static
    {
        $id = $device * 10 + $rule;
        $this->alerts[$id] = ['id' => (string) $id, 'device_id' => (string) $device, 'rule_id' => (string) $rule, 'state' => (string) $state];

        return $this;
    }

    public function clear(int $device, int $rule = 1): static
    {
        unset($this->alerts[$device * 10 + $rule]);

        return $this;
    }
}

beforeEach(function () {
    Notification::fake();
    $this->nms = new FakeLibreNms;
    $this->nmsB = new FakeLibreNms;
    Http::preventStrayRequests();
    Http::fake([
        'nms-a.test/*' => fn (Request $r) => $this->nms->answer($r),
        'nms-b.test/*' => fn (Request $r) => $this->nmsB->answer($r),
    ]);
    IssueType::create(['name' => 'MikroTik', 'slug' => 'mikrotik']);
    $this->make = fn (string $host) => LibrenmsConnection::create(['telco_id' => Telco::factory()->create()->id,
        'base_url' => "https://{$host}", 'api_token' => 'SECRET-TOKEN'])->refresh();
    $this->conn = ($this->make)('nms-a.test');
    $this->sync = fn (?LibrenmsConnection $c = null) => SyncLibreNmsDevices::dispatchSync(($c ?? $this->conn)->id);
    // Runs the every-minute check for the given number of minutes.
    $this->run = function (int $minutes = 1, ?LibrenmsConnection $c = null) {
        for ($i = 0; $i < $minutes; $i++) {
            PollLibreNmsAlerts::dispatchSync(($c ?? $this->conn)->id);
            $this->travel(1)->minutes();
        }
    };
});

it('waits out the hold time, then opens one ticket', function () {
    $this->nms->device(1)->raise(1);
    ($this->sync)();

    ($this->run)(5);
    expect(Ticket::count())->toBe(0)->and(MonitorAlert::count())->toBe(1);

    ($this->run)(5);
    $ticket = Ticket::sole();
    expect($ticket)->telco_id->toBe($this->conn->telco_id)->source->toBe(TicketSource::LibreNms)
        ->severity->toBe(Severity::S2)->subject->toBe('router1: Device down')
        ->and($ticket->asset->ip)->toBe('10.0.0.1')
        ->and($ticket->site->name)->toBe('Main POP')
        ->and($ticket->issueType->slug)->toBe('mikrotik');
});

it('ignores blips, warnings and devices we do not support', function () {
    $this->nms->device(1)->device(2)->device(3, 'huawei-olt')->raise(1)->raise(2, 2)->raise(3);
    ($this->sync)();
    ($this->run)(2);
    $this->nms->clear(1);
    ($this->run)(15);

    expect(Ticket::count())->toBe(0)->and(MonitorAlert::whereNotNull('open_key')->count())->toBe(2);

    Asset::where('librenms_device_id', 3)->update(['in_scope' => true]);
    ($this->run)(1);
    expect(Ticket::count())->toBe(1);
});

it('keeps an alert open when its state changes to acknowledged or worse', function (int $state) {
    $this->nms->device(1)->raise(1);
    ($this->sync)();
    ($this->run)(7);
    $this->nms->raise(1, 1, $state);
    ($this->run)(20);

    expect(MonitorAlert::sole()->cleared_at)->toBeNull()->and(Ticket::sole()->status)->toBe(TicketStatus::New);
})->with([2, 3, 4, 5]);

it('resolves itself after a lasting recovery if nobody touched it', function () {
    $this->nms->device(1)->raise(1);
    ($this->sync)();
    ($this->run)(7);
    $this->nms->clear(1);
    ($this->run)(5);
    expect(Ticket::sole()->status)->toBe(TicketStatus::New)
        ->and(Ticket::sole()->messages()->sole()->body)->toContain('recovered');

    ($this->run)(15);
    expect(Ticket::sole())->status->toBe(TicketStatus::Resolved)->close_reason->toBe(CloseReason::Recovered);
});

it('leaves a ticket open after recovery once staff have worked on it', function () {
    $this->nms->device(1)->raise(1);
    ($this->sync)();
    ($this->run)(7);
    app(TicketService::class)->reply(Ticket::sole(), User::factory()->create(), 'Looking', true, TicketSource::Staff);
    $this->nms->clear(1);
    ($this->run)(30);

    expect(Ticket::sole()->status->isActive())->toBeTrue();
});

it('reuses the ticket when an alert flaps, even when LibreNMS reuses the alert ID', function () {
    $this->nms->device(1)->raise(1);
    ($this->sync)();
    ($this->run)(7);
    $this->nms->clear(1);
    ($this->run)(20);
    expect(Ticket::sole()->status)->toBe(TicketStatus::Resolved);

    $this->nms->raise(1);
    ($this->run)(7);
    expect(Ticket::sole()->status)->toBe(TicketStatus::Open)->and(MonitorAlert::count())->toBe(2);

    $this->nms->clear(1);
    ($this->run)(20);
    $this->travel(2)->days();
    $this->nms->raise(1);
    ($this->run)(7);
    expect(Ticket::count())->toBe(2);
});

it('does not reopen a ticket staff closed as out of scope', function () {
    $this->nms->device(1)->raise(1);
    ($this->sync)();
    ($this->run)(7);
    app(TicketService::class)->changeStatus(Ticket::sole(), TicketStatus::Closed, User::factory()->create(), CloseReason::OutOfScope);
    $this->nms->clear(1);
    ($this->run)(3);
    $this->nms->raise(1);
    ($this->run)(10);

    expect(Ticket::sole()->status)->toBe(TicketStatus::Closed);
});

it('opens one ticket for a mass outage, including late arrivals', function () {
    foreach (range(1, 14) as $i) {
        $this->nms->device($i);
    }
    ($this->sync)();
    foreach (range(1, 6) as $i) {
        $this->nms->raise($i);
    }
    ($this->run)(3);
    foreach (range(7, 12) as $i) {
        $this->nms->raise($i);
    }
    ($this->run)(4);
    expect(Ticket::sole())->severity->toBe(Severity::S1)->subject->toContain('12 devices');

    $this->nms->raise(13);
    ($this->run)(8);
    expect(Ticket::count())->toBe(1)->and(Ticket::sole()->alerts()->count())->toBe(13);
});

it('puts several alerts on a device, or behind a dead parent, on one ticket', function () {
    $this->nms->device(1)->device(2, 'linux', 1)->device(3)->raise(1);
    ($this->sync)();
    ($this->run)(8);

    // 30 minutes later, a child behind the dead parent still joins router1's ticket,
    // while an unrelated device opens its own ticket.
    $this->travel(30)->minutes();
    $this->nms->raise(2)->raise(3);
    ($this->run)(8);

    expect(Ticket::count())->toBe(2)
        ->and(Ticket::where('subject', 'like', 'router1%')->sole()->alerts()->pluck('device_id')->sort()->values()->all())->toBe([1, 2]);
});

it('automatically combines alerts from multiple devices going down around the same time into one ticket', function () {
    $this->nms->device(1)->device(2)->device(3)->device(4);
    ($this->sync)();

    $this->nms->raise(1)->raise(2);
    ($this->run)(7);

    $ticket = Ticket::sole();
    expect($ticket)->severity->toBe(Severity::S2)->subject->toContain('router1: Device down (+1 more)')
        ->and($ticket->alerts()->pluck('device_id')->sort()->values()->all())->toBe([1, 2]);

    // More devices going down a few minutes later join the same ticket automatically.
    $this->nms->raise(3)->raise(4);
    ($this->run)(7);

    expect(Ticket::count())->toBe(1)
        ->and($ticket->alerts()->pluck('device_id')->sort()->values()->all())->toBe([1, 2, 3, 4]);
});

it('throttles duplicate LibreNMS notifications and skips re-paging on quick flaps', function () {
    $supervisor = User::factory()->role(Role::Supervisor)->create();
    $tickets = app(TicketService::class);

    $first = $tickets->create([
        'telco_id' => $this->conn->telco_id,
        'subject' => 'router1: Link Down',
        'description' => 'x',
        'severity' => Severity::S2,
    ], TicketSource::LibreNms, null);

    $second = $tickets->create([
        'telco_id' => $this->conn->telco_id,
        'subject' => 'router2: Link Down',
        'description' => 'x',
        'severity' => Severity::S2,
    ], TicketSource::LibreNms, null);

    // Same company within 15 min: only one TicketAlert sent, and second ticket doesn't start a second pager loop.
    Notification::assertSentToTimes($supervisor, TicketAlert::class, 1);
    expect($first->fresh()->urgent_since)->not->toBeNull()
        ->and($second->fresh()->urgent_since)->toBeNull();

    // Flapping: staff acknowledges, ticket resolves, then LibreNMS reopens it 10 minutes later without re-paging.
    $tickets->acknowledge($first->fresh(), $supervisor);
    $tickets->changeStatus($first->fresh(), TicketStatus::Resolved, null, CloseReason::Recovered);
    $this->travel(10)->minutes();
    $tickets->changeStatus($first->fresh(), TicketStatus::Open, null);

    expect($first->fresh()->acknowledged_at)->not->toBeNull();
});

it('collapses duplicate Device Down rules for the same device in ticket messages', function () {
    $this->nms->device(1);
    ($this->sync)();
    $asset = Asset::where('librenms_device_id', 1)->firstOrFail();

    app(AlertTicketService::class)->process($this->conn, [
        101 => ['id' => '101', 'device_id' => '1', 'rule_id' => '1', 'state' => '1', 'severity' => 'critical'],
        102 => ['id' => '102', 'device_id' => '1', 'rule_id' => '3', 'state' => '1', 'severity' => 'critical'],
    ], [
        1 => ['name' => 'Device Down! Due to no ICMP response.', 'severity' => 'critical'],
        3 => ['name' => 'Device Down (SNMP unreachable)', 'severity' => 'critical'],
    ]);

    $this->travel(6)->minutes();

    app(AlertTicketService::class)->process($this->conn, [
        101 => ['id' => '101', 'device_id' => '1', 'rule_id' => '1', 'state' => '1', 'severity' => 'critical'],
        102 => ['id' => '102', 'device_id' => '1', 'rule_id' => '3', 'state' => '1', 'severity' => 'critical'],
    ], [
        1 => ['name' => 'Device Down! Due to no ICMP response.', 'severity' => 'critical'],
        3 => ['name' => 'Device Down (SNMP unreachable)', 'severity' => 'critical'],
    ]);

    $ticket = Ticket::sole();
    expect($ticket->alerts()->where('asset_id', $asset->id)->count())->toBe(2)
        ->and($ticket->description)->toContain('Device Down! Due to no ICMP response.')
        ->and($ticket->description)->not->toContain('SNMP unreachable')
        ->and($ticket->messages()->count())->toBe(0);
});

it('never mistakes a failed check for a recovery, and warns staff once', function (int $status) {
    $admin = User::factory()->role(Role::Admin)->create();
    $this->nms->device(1)->raise(1);
    ($this->sync)();
    ($this->run)(7);

    $this->nms->failWith = $status;
    ($this->run)(30);
    expect(MonitorAlert::sole()->cleared_at)->toBeNull()
        ->and(Ticket::sole()->status)->toBe(TicketStatus::New)
        ->and($this->conn->fresh()->failing_since)->not->toBeNull()
        ->and($this->conn->fresh()->last_error)->not->toContain('SECRET');
    Notification::assertSentToTimes($admin, MonitoringDown::class, 1);

    $this->nms->failWith = null;
    ($this->run)(1);
    expect($this->conn->fresh()->failing_since)->toBeNull();
})->with([500, 401, 302]);

it('keeps telcos apart when their device and alert IDs overlap', function () {
    $other = ($this->make)('nms-b.test');
    $this->nms->device(1)->raise(1);
    $this->nmsB->device(1);
    ($this->sync)();
    ($this->sync)($other);
    for ($i = 0; $i < 8; $i++) {
        PollLibreNmsAlerts::dispatchSync($other->id);
        ($this->run)(1);
    }

    expect(Ticket::sole()->telco_id)->toBe($this->conn->telco_id)
        ->and(Asset::count())->toBe(2)
        ->and(Ticket::sole()->asset->telco_id)->toBe($this->conn->telco_id);

    $this->nmsB->raise(1);
    ($this->run)(8, $other);
    expect(Ticket::where('telco_id', $other->telco_id)->count())->toBe(1);
});

it('speaks to both current and older servers', function (bool $legacy, string $style, string $header) {
    $this->nms->legacyOnly = $legacy;
    (new LibreNmsClient($this->conn))->connect();

    expect($this->conn->fresh()->api_style)->toBe($style);
    Http::assertSent(fn (Request $r) => $r->hasHeader($header));
})->with([[false, 'current', 'Authorization'], [true, 'legacy', 'X-Auth-Token']]);

it('requires https unless plain http is allowed, and stores the token encrypted', function () {
    $this->conn->update(['base_url' => 'http://nms-a.test']);
    expect(fn () => (new LibreNmsClient($this->conn))->connect())->toThrow(LibreNmsException::class);

    $this->conn->update(['allow_http' => true]);
    (new LibreNmsClient($this->conn))->connect();

    expect(DB::table('librenms_connections')->value('api_token'))->not->toContain('SECRET')
        ->and($this->conn->fresh()->toJson())->not->toContain('SECRET');
});

it('syncs devices without losing staff notes, and archives removed ones', function () {
    $this->nms->device(1)->device(2, 'linux', 1);
    ($this->sync)();
    [$one, $two] = Asset::orderBy('librenms_device_id')->get()->all();
    $one->update(['notes' => 'Keep me', 'in_scope' => false]);
    expect($two->parent_id)->toBe($one->id);

    unset($this->nms->devices[2]);
    ($this->sync)();
    expect($one->fresh())->notes->toBe('Keep me')->in_scope->toBeFalse()
        ->and($two->fresh()->archived_at)->not->toBeNull();

    $this->nms->devices = [];
    ($this->sync)();
    expect($one->fresh()->archived_at)->toBeNull()->and($this->conn->fresh()->last_error)->toContain('no devices');
});

it('keeps coordinates staff entered when LibreNMS has none', function () {
    $this->nms->device(1)->where = ['lat' => null, 'lng' => null];
    ($this->sync)();
    Site::sole()->update(['lat' => 15.145, 'lng' => 120.5887]);

    ($this->sync)();
    expect((float) Site::sole()->lat)->toBe(15.145);

    $this->nms->where = ['lat' => 10.3, 'lng' => 123.9];
    ($this->sync)();
    expect((float) Site::sole()->lat)->toBe(10.3);
});

it('turns a device staff typed in into the LibreNMS one, instead of adding it twice', function (array $typed) {
    $device = Asset::create(['telco_id' => $this->conn->telco_id, 'notes' => 'Keep me', ...$typed]);
    $this->nms->device(1);

    ($this->sync)();
    ($this->sync)();

    expect(Asset::sole())->id->toBe($device->id)->librenms_device_id->toBe(1)->name->toBe('router1')->notes->toBe('Keep me');
})->with(['same address' => [['name' => 'Core', 'ip' => '10.0.0.1']], 'same name' => [['name' => 'router1']]]);

it('adds a device of its own when the typed-in one might be different', function () {
    $other = Telco::factory()->create();
    Asset::create(['telco_id' => $other->id, 'name' => 'router1', 'ip' => '10.0.0.1']);
    Asset::create(['telco_id' => $this->conn->telco_id, 'name' => 'router1', 'ip' => '10.0.0.99']);
    Asset::create(['telco_id' => $this->conn->telco_id, 'name' => 'a', 'ip' => '10.0.0.2']);
    Asset::create(['telco_id' => $this->conn->telco_id, 'name' => 'b', 'ip' => '10.0.0.2']);
    $this->nms->device(1)->device(2);

    ($this->sync)();

    expect(Asset::count())->toBe(6);
});

it('lets staff fetch devices now, only from companies that are connected', function () {
    Queue::fake();
    Filament::setCurrentPanel('admin');
    config(['app.require_staff_mfa' => false]);
    ($this->make)('nms-b.test')->update(['is_enabled' => false]);
    $this->actingAs(User::factory()->create());

    livewire(ListAssets::class)->callAction('sync')->assertHasNoActionErrors();
    Queue::assertPushed(SyncLibreNmsDevices::class, 1);

    $this->conn->update(['is_enabled' => false]);
    livewire(ListAssets::class)->assertActionHidden('sync');
});

it('lets staff turn a warning into a ticket once', function () {
    $this->nms->device(1)->raise(1, 2);
    ($this->sync)();
    ($this->run)(1);
    $agent = User::factory()->create();
    $service = app(AlertTicketService::class);

    $first = $service->createFromAlert(MonitorAlert::sole(), $agent);
    expect($service->createFromAlert(MonitorAlert::sole(), $agent)->id)->toBe($first->id)
        ->and($first->severity)->toBe(Severity::S3);
});

it('links devices and alerts to the company\'s own LibreNMS', function () {
    $this->nms->device(7)->raise(1, 7);
    ($this->sync)();
    ($this->run)(1);
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->create());
    $url = 'https://nms-a.test/device/7';

    expect(Asset::sole()->librenmsUrl())->toBe($url);
    livewire(ListAssets::class)->assertActionHasUrl(TestAction::make('librenms')->table(Asset::sole()), $url);
    livewire(ListAssets::class)->assertSee($url);
    $this->get("/admin/devices/{$this->conn->assets()->sole()->id}")->assertSee($url);

    Asset::sole()->update(['librenms_device_id' => null]);
    expect(Asset::sole()->librenmsUrl())->toBeNull();
});

it('lists a company\'s own alerts on its page', function () {
    $this->nms->device(1)->raise(1, 1);
    $this->nmsB->device(2)->raise(2, 2);
    $other = ($this->make)('nms-b.test');
    ($this->sync)();
    ($this->sync)($other);
    ($this->run)(1);
    ($this->run)(1, $other);
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->create());

    livewire(AlertsRelationManager::class, ['ownerRecord' => $this->conn->telco, 'pageClass' => ViewTelco::class])
        ->assertCanSeeTableRecords($this->conn->alerts)->assertCanNotSeeTableRecords($other->alerts)->assertSee('https://nms-a.test/device/1')->assertSee('Last checked');
    expect(AlertsRelationManager::getBadge($this->conn->telco, ViewTelco::class))->toBe('1');
});

// Faults

it('says what exactly failed, and keeps no device passwords', function () {
    $this->nms->device(1)->raise(1);
    $port = fn (int $n) => ['ifName' => "ether{$n}", 'ifAlias' => 'Uplink', 'ifOperStatus' => 'down', 'community' => 'SNMP-SECRET', 'authpass' => 'SNMP-SECRET'];
    $this->nms->alerts[11] += ['details' => ['rule' => array_map($port, range(1, 7)), 'contacts' => ['a@b.test' => 'x']]];
    ($this->sync)();
    ($this->run)(10);

    $alert = MonitorAlert::sole();
    expect($alert->fault)->toStartWith('Port ether1 (Uplink): down; ')->toEndWith('and 2 more')
        ->and(json_encode($alert->getAttributes()))->not->toContain('SECRET')
        ->and(Ticket::sole()->description)->toContain('ether1')->not->toContain('SECRET');
});

it('reads every kind of fault', function (mixed $details, ?string $says) {
    expect(Fault::describe(['details' => $details]))->toBe($says);
})->with([
    'sensor' => [['rule' => [['sensor_descr' => 'CPU temperature', 'sensor_class' => 'temperature', 'sensor_current' => 81.5]]], 'CPU temperature (temperature): 81.5'],
    'disk' => [['rule' => [['storage_descr' => '/', 'storage_perc' => '96.4']]], 'Disk /: 96%'],
    'service' => [['rule' => [['service_type' => 'http', 'service_message' => 'Timed out']]], 'Service http: Timed out'],
    'device' => [['rule' => [['status' => 0, 'status_reason' => 'icmp']]], 'No answer to ICMP'],
    'sent as text' => [json_encode(['rule' => [['bgpPeerIdentifier' => '10.0.0.9', 'bgpPeerState' => 'idle']]]), 'BGP peer 10.0.0.9: idle'],
    'nothing useful' => [['rule' => [['hostname' => 'x', 'ifName' => ['odd']]]], null],
    'older LibreNMS' => [null, null],
    'nonsense' => ['not json', null],
]);

describe('several at once', function () {
    beforeEach(function () {
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->agent = User::factory()->create());
        $this->other = ($this->make)('nms-b.test');
        $this->nms->device(1)->device(2)->raise(1, 2)->raise(2, 2);
        $this->nmsB->device(3)->raise(3, 2);
        ($this->sync)();
        ($this->sync)($this->other);
        ($this->run)(1);
        ($this->run)(1, $this->other);
    });

    it('creates one ticket for each company', function () {
        livewire(ListMonitorAlerts::class)->selectTableRecords(MonitorAlert::all())
            ->callAction(TestAction::make('ticket')->table()->bulk(), ['subject' => null, 'severity' => 's3'])->assertHasNoFormErrors()->assertNotified('Created 2 tickets');

        $ticket = Ticket::firstWhere('telco_id', $this->conn->telco_id);
        expect(Ticket::count())->toBe(2)->and($ticket)->subject->toBe('2 LibreNMS alerts on 2 devices')->severity->toBe(Severity::S3)->answers->toBeNull()
            ->and($ticket->alerts()->count())->toBe(2)
            ->and(Ticket::firstWhere('telco_id', $this->other->telco_id)->alerts()->sole()->telco_id)->toBe($this->other->telco_id);

        livewire(ListMonitorAlerts::class)->selectTableRecords(MonitorAlert::all())->callAction(TestAction::make('ticket')->table()->bulk(), ['severity' => 's3'])->assertNotified('They are all on tickets already');
        expect(Ticket::count())->toBe(2);
    });

    it('suggests how serious the ticket is', function () {
        $this->nms->raise(1);
        ($this->run)(1);

        livewire(ListMonitorAlerts::class)->selectTableRecords(MonitorAlert::all())->mountAction(TestAction::make('ticket')->table()->bulk())->assertSchemaStateSet(['severity' => Severity::S2]);
    });

    it('adds only that company\'s alerts to a ticket', function () {
        $ticket = app(TicketService::class)->create(['telco_id' => $this->conn->telco_id, 'subject' => 'x', 'description' => 'x'], TicketSource::Staff, $this->agent);

        livewire(ListMonitorAlerts::class)->selectTableRecords(MonitorAlert::all())->callAction(TestAction::make('existing')->table()->bulk(), ['ticket_id' => $ticket->id])->assertNotified();

        expect($ticket->alerts()->pluck('telco_id')->all())->toBe([$this->conn->telco_id, $this->conn->telco_id])->and($ticket->messages()->count())->toBe(1);
    });

    it('dismisses alerts until they happen again', function () {
        $this->nms->raise(1);
        ($this->run)(1);
        $alerts = $this->conn->alerts()->get();

        livewire(ListMonitorAlerts::class)->selectTableRecords($alerts)->callAction(TestAction::make('dismiss')->table()->bulk())->assertCanNotSeeTableRecords($alerts);
        livewire(ListMonitorAlerts::class)->filterTable('status', 'dismissed')->assertCanSeeTableRecords($alerts);
        ($this->run)(20);
        expect(Ticket::count())->toBe(0);

        $this->nms->clear(1);
        ($this->run)(5);
        $this->nms->raise(1);
        ($this->run)(10);
        expect(Ticket::count())->toBe(1);
    });

    it('brings dismissed alerts back', function () {
        $alerts = $this->conn->alerts()->get();
        app(AlertTicketService::class)->dismiss($alerts, $this->agent);

        livewire(ListMonitorAlerts::class)->filterTable('status', 'dismissed')->selectTableRecords($alerts)->callAction(TestAction::make('bringBack')->table()->bulk());

        livewire(ListMonitorAlerts::class)->assertCanSeeTableRecords($alerts);
    });
});

it('shows 100 rows at first, and up to 500', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->create());
    $table = livewire(ListMonitorAlerts::class)->instance();

    expect($table->getTableRecordsPerPage())->toBe(100)->and($table->getTable()->getPaginationPageOptions())->toContain(250, 500);
});

it('names a device by what people call it, and lists everything that traces it in the alert', function () {
    $this->nms->device(1);
    $this->nms->devices[1] = [...$this->nms->devices[1], 'hostname' => '10.37.0.13', 'ip' => '10.37.0.13', 'display' => '10.37.0.13', 'sysName' => 'CCR-BULI', 'purpose' => 'Buli core switch'];
    $this->nms->raise(1);
    ($this->sync)();
    ($this->run)(5);
    ($this->run)(5);

    expect(Asset::sole())->name->toBe('CCR-BULI')->sys_name->toBe('CCR-BULI')->description->toBe('Buli core switch')
        ->and(Ticket::sole()->description)->toContain('• CCR-BULI · Buli core switch (10.37.0.13): Device down');
});
