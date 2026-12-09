<?php

use App\Livewire\DeviceMonitor;
use App\Livewire\HistoryLog;
use App\Models\Asset;
use App\Models\LibrenmsConnection;
use App\Models\MonitorAlert;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Http::preventStrayRequests();
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create();
    $this->connection = LibrenmsConnection::create(['telco_id' => $this->telco->id, 'base_url' => 'https://nms.test', 'api_token' => 'SECRET-TOKEN', 'is_enabled' => true]);
    $this->device = Asset::create(['telco_id' => $this->telco->id, 'name' => 'core', 'os' => 'routeros', 'librenms_device_id' => 7, 'librenms_connection_id' => $this->connection->id]);
    $this->actingAs(User::factory()->create());
    $this->fake = fn (array $answers = []) => Http::fake($answers + [
        'nms.test/api/v0/devices/7/graphs' => Http::response(['graphs' => [['name' => 'device_icmp_perf'], ['name' => 'device_something_else']]]),
        'nms.test/api/v0/devices/7/health' => Http::response(['graphs' => [['name' => 'device_processor']]]),
        'nms.test/api/v0/logs/eventlog/7*' => Http::response(['logs' => [['datetime' => '2026-12-09 01:00:00', 'message' => 'ether1 <b>down</b>', 'type' => 'interface', 'severity' => '5']]]),
        'nms.test/api/v0/logs/syslog/7*' => Http::response(['logs' => [['timestamp' => '2026-12-09 02:00:00', 'msg' => 'login failure', 'program' => 'ROUTEROS', 'priority' => 'warning']]]),
    ]);
    $this->monitor = fn () => Livewire::withoutLazyLoading()->test(DeviceMonitor::class, ['record' => $this->device]);
});

it('shows a device\'s graphs and logs', function () {
    ($this->fake)();

    $this->get("/admin/devices/{$this->device->id}")->assertOk()->assertSee('Getting graphs and logs');
    ($this->monitor)()->assertSee('Traffic')->assertSee('Processor')->assertSee('Ping')->assertDontSee('Temperature')->assertSee("/devices/{$this->device->id}/graphs/device_processor")
        ->assertSee('ether1 <b>down</b>')->assertSee('Error')
        ->set('log', 'syslog')->assertSee('login failure')->assertSee('Warning')->assertDontSee('SECRET-TOKEN');
});

it('passes on a graph without giving away the token', function () {
    ($this->fake)(['nms.test/api/v0/devices/7/device_bits*' => Http::response('PNG', 200, ['Content-Type' => 'image/png'])]);

    $this->get(route('devices.graph', [$this->device, 'device_bits', 'days' => 7]))->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff')->assertContent('PNG');
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer SECRET-TOKEN') && (int) $r['to'] - (int) $r['from'] === 7 * 86400);
});

it('refuses what is not a graph', function (array $fake, string $type) {
    ($this->fake)($fake);

    $this->get(route('devices.graph', [$this->device, $type]))->assertNotFound();
})->with([
    'a web page' => [['nms.test/*' => fn () => Http::response('<script>', 200, ['Content-Type' => 'text/html'])], 'device_bits'],
    'an error' => [['nms.test/*' => fn () => Http::response([], 500)], 'device_bits'],
    'another kind of page' => [[], 'outages'],
]);

it('never shows companies a graph', function () {
    $this->actingAs(User::factory()->forTelco($this->telco)->create());

    $this->get(route('devices.graph', [$this->device, 'device_bits']))->assertForbidden();
    ($this->monitor)()->assertForbidden();
});

it('says what went wrong, and does not keep asking a server that is down', function () {
    $asked = 0;
    Http::fake(function () use (&$asked) {
        $asked++;
        throw new ConnectionException('x');
    });

    ($this->monitor)()->assertSee('Could not reach the LibreNMS server.');
    ($this->monitor)();
    expect($asked)->toBe(1);
});

it('says when it may not read logs', function () {
    ($this->fake)(['nms.test/api/v0/logs/eventlog/7*' => Http::response([], 403)]);

    ($this->monitor)()->assertSee('not allowed to read logs')->assertSee('Traffic');
});

it('asks nothing about devices that are not in LibreNMS', function () {
    $this->connection->update(['is_enabled' => false]);

    $this->get("/admin/devices/{$this->device->id}")->assertOk()->assertDontSee('Getting graphs and logs');
    $this->get(route('devices.graph', [$this->device, 'device_bits']))->assertNotFound();
});

it('links its history to LibreNMS', function () {
    Ticket::factory()->for($this->telco)->create(['asset_id' => $this->device->id]);
    MonitorAlert::create(['telco_id' => $this->telco->id, 'librenms_connection_id' => $this->connection->id, 'asset_id' => $this->device->id, 'external_id' => 1, 'rule_id' => 1, 'device_id' => 7, 'rule_name' => 'Down', 'severity' => 'critical', 'raised_at' => now()->subHour(), 'last_seen_at' => now()]);

    livewire(HistoryLog::class, ['record' => $this->device])->assertSee('href="https://nms.test/device/7"', false)->assertSee('href="https://nms.test/device/7/alerts"', false);
    $this->get("/admin/devices/{$this->device->id}")->assertSee('All alerts in LibreNMS');
});
