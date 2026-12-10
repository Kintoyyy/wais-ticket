<?php

use App\Enums\Role;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Livewire\ProxmoxOverview;
use App\Models\Telco;
use App\Models\ToolConnection;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create();
    ToolConnection::create(['telco_id' => $this->telco->id, 'kind' => ToolConnection::PROXMOX, 'base_url' => 'https://pve.test:8006', 'username' => 'wais@pve!t', 'secret' => 'hush', 'is_enabled' => true]);
    $this->actingAs(User::factory()->role(Role::Agent)->create());

    $this->failedBackup = 'UPID:pve2:0000ABCD:00112233:675A1B2C:vzdump:105:root@pam:';
    Http::fake([
        'pve.test:8006/api2/json/cluster/resources' => Http::response(['data' => [
            ['type' => 'node', 'node' => 'pve1', 'status' => 'online'],
            ['type' => 'node', 'node' => 'pve2', 'status' => 'online'],
            ['type' => 'qemu', 'vmid' => 101, 'name' => 'radius', 'node' => 'pve1', 'status' => 'running', 'cpu' => 0.12, 'mem' => 2147483648, 'maxmem' => 4294967296, 'uptime' => 90061],
            ['type' => 'lxc', 'vmid' => 105, 'name' => 'dns', 'node' => 'pve2', 'status' => 'running', 'cpu' => 0.01, 'mem' => 1, 'maxmem' => 4, 'uptime' => 600],
            ['type' => 'qemu', 'vmid' => 110, 'name' => 'billing', 'node' => 'pve1', 'status' => 'stopped', 'hastate' => 'started'],
            ['type' => 'qemu', 'vmid' => 120, 'name' => 'old-test', 'node' => 'pve1', 'status' => 'stopped'],
            ['type' => 'qemu', 'vmid' => 9000, 'name' => 'ubuntu-template', 'node' => 'pve1', 'status' => 'stopped', 'template' => 1],
            ['type' => 'storage', 'storage' => 'local', 'node' => 'pve1'],
        ]]),
        'pve.test:8006/api2/json/cluster/tasks' => Http::response(['data' => [
            ['upid' => $this->failedBackup, 'node' => 'pve2', 'type' => 'vzdump', 'id' => '105', 'user' => 'root@pam', 'starttime' => now()->subHour()->timestamp, 'endtime' => now()->subMinutes(50)->timestamp, 'status' => 'job errors'],
            ['upid' => 'UPID:pve1:0000ABCE:00112234:675A1B2D:qmstart:101:wais@pve:', 'node' => 'pve1', 'type' => 'qmstart', 'id' => '101', 'user' => 'wais@pve', 'starttime' => now()->subHours(2)->timestamp, 'endtime' => now()->subHours(2)->timestamp, 'status' => 'OK'],
        ]]),
        'pve.test:8006/api2/json/nodes/pve2/tasks/*' => Http::response(['data' => [['n' => 1, 't' => 'INFO: starting new backup job'], ['n' => 2, 't' => 'ERROR: Backup of VM 105 failed - no space left on device']]]),
    ]);
});

it('lists every VM and container with its health, problems first', function () {
    livewire(ProxmoxOverview::class, ['record' => $this->telco])
        ->assertSeeInOrder(['billing', 'Should be running', 'dns', 'Running, task failed', 'old-test', 'Stopped', 'radius', 'Running'])
        ->assertSee(['2 with a problem', '1 running', '1 stopped', '50%'])
        ->assertDontSee('ubuntu-template');

    // The cache refuses objects outside tests, so only plain values may go in.
    expect(serialize(Cache::get("proxmox:overview:{$this->telco->id}")))->not->toMatch('/(^|[;{])O:\d+:/');
});

it('shows the newest tasks and one task\'s log', function () {
    livewire(ProxmoxOverview::class, ['record' => $this->telco])
        ->assertSee(['Backup', 'job errors', 'Start'])
        ->call('showTasksFor', 101)->assertSee('Tasks for radius')
        ->call('showLog', $this->failedBackup)->assertSee('no space left on device')->assertDispatched('open-modal');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/nodes/pve2/tasks/'.rawurlencode($this->failedBackup).'/log')
        && $r->hasHeader('Authorization', 'PVEAPIToken=wais@pve!t=hush') && $r->method() === 'GET');
});

it('opens only logs of tasks it listed', function () {
    livewire(ProxmoxOverview::class, ['record' => $this->telco])->call('showLog', 'UPID:pve1:../../access/users')->assertNotFound();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'access'));
});

it('says so when Proxmox cannot be reached, and the page still opens', function () {
    ToolConnection::query()->update(['base_url' => 'https://down.test']);
    Http::fake(['down.test/*' => Http::response('', 500)]);

    livewire(ProxmoxOverview::class, ['record' => $this->telco])->assertSee(['Not reachable', 'HTTP 500']);
    livewire(ViewTelco::class, ['record' => $this->telco->id])->assertOk()->assertSee('Virtual machines and containers');
});

it('is never shown to a company', function () {
    $this->actingAs(User::factory()->forTelco($this->telco)->create());

    livewire(ProxmoxOverview::class, ['record' => $this->telco])->assertForbidden();
});

it('explains a token that can see the servers but no VMs', function () {
    ToolConnection::query()->update(['base_url' => 'https://blind.test']);
    Http::fake([
        'blind.test/api2/json/cluster/resources' => Http::response(['data' => [['type' => 'node', 'node' => 'pve', 'status' => 'online']]]),
        'blind.test/api2/json/cluster/tasks' => Http::response(['data' => []]),
    ]);

    livewire(ProxmoxOverview::class, ['record' => $this->telco])
        ->assertSee(['No VMs or containers came back', "pveum acl modify / --tokens 'wais@pve!t' --roles PVEAuditor"], false);
});
