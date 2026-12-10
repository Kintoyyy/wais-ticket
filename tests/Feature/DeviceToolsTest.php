<?php

use App\Enums\Role;
use App\Filament\Admin\Resources\TelcoResource\Pages\EditTelco;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Livewire\ConfigHistory;
use App\Livewire\DeviceHealth;
use App\Models\Asset;
use App\Models\LibrenmsConnection;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\ToolConnection;
use App\Models\User;
use App\Services\Tools\OxidizedClient;
use App\Services\Tools\ProxmoxClient;
use App\Services\Tools\ToolException;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    Http::preventStrayRequests();
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create();
    $this->asset = Asset::create(['telco_id' => $this->telco->id, 'name' => 'core-router', 'hostname' => 'core.islanet.test', 'ip' => '10.0.0.1', 'os' => 'routeros']);
    $this->ticket = Ticket::factory()->for($this->telco)->create(['asset_id' => $this->asset->id]);
    $this->connect = fn (string $kind, array $with = []) => ToolConnection::create(['telco_id' => $this->telco->id, 'kind' => $kind, 'base_url' => "https://{$kind}.test", 'username' => 'wais@pve!t', 'secret' => 'hush', ...$with]);
    $this->oxidized = fn () => Http::fake([
        '*/nodes.json' => Http::response([['name' => 'other', 'group' => 'x', 'ip' => '10.9.9.9', 'full_name' => 'x/other'], ['name' => 'core-router', 'group' => 'isl', 'ip' => '10.0.0.1', 'full_name' => 'isl/core-router']]),
        '*/node/version.json*' => Http::response([['oid' => 'abcdef1234567', 'time' => now()->subHours(2)->toIso8601String()], ['oid' => 'not a commit', 'time' => 'x']]),
        '*/node/version/diffs*' => Http::response(["-/ip dns set servers=1.1.1.1\n", "+/ip dns set servers=9.9.9.9\n", "+add name=x password=\"top secret\"\n"]),
    ]);
    $this->agent = User::factory()->create();
});

it('shows what changed on a router, with secrets hidden', function () {
    ($this->connect)('oxidized');
    ($this->oxidized)();
    $this->actingAs($this->agent);

    Livewire::withoutLazyLoading()->test(ConfigHistory::class, ['record' => $this->ticket])
        ->assertSee('Changed in the day before this ticket')
        ->call('show', 'abcdef1234567')
        ->assertSee('servers=9.9.9.9')->assertDontSee('top secret');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'diffs') && $r['node'] === 'core-router' && $r['group'] === 'isl');
});

it('hides anything that unlocks something', function (string $line, string $secret) {
    expect(OxidizedClient::hideSecrets($line))->not->toContain($secret)->toContain('[hidden]');
})->with([
    ['+add name=ana password=hunter2 profile=10M', 'hunter2'],
    ['add name=wifi wpa2-pre-shared-key="my key" mode=dynamic', 'my key'],
    ['set secret=abc123 service=ppp', 'abc123'],
    ['add private-key="qqq="', 'qqq'],
    ['enable secret 5 $1$abcd', '$1$abcd'],
    ['snmp-server community s3cret RO', 's3cret'],
    ['/snmp community set [ find default=yes ] name=s3cret', 's3cret'],
]);

it('leaves ordinary config readable', function () {
    $line = '+/ip address add address=10.0.0.1/24 interface=ether1 comment="main link"';

    expect(OxidizedClient::hideSecrets($line))->toBe($line);
});

it('shows VM health and the newest backup', function () {
    $this->asset->update(['name' => 'RADIUS-vm', 'hostname' => null]);
    ($this->connect)('proxmox');
    Http::fake([
        '*/cluster/resources*' => Http::response(['data' => [['vmid' => 101, 'name' => 'radius-vm', 'node' => 'pve1', 'status' => 'running', 'cpu' => 0.42, 'mem' => 95, 'maxmem' => 100, 'disk' => 0, 'maxdisk' => 100]]]),
        '*/nodes/pve1/storage?*' => Http::response(['data' => [['storage' => 'local'], ['storage' => 'nas']]]),
        '*/storage/local/content*' => Http::response('', 500),
        '*/storage/nas/content*' => Http::response(['data' => [['ctime' => now()->subDays(9)->timestamp], ['ctime' => now()->subDays(3)->timestamp]]]),
    ]);
    $this->actingAs($this->agent);

    Livewire::withoutLazyLoading()->test(DeviceHealth::class, ['record' => $this->ticket])
        ->assertSeeInOrder(['Running', '3 days ago', 'CPU', '42%', 'Memory', '95%'])->assertDontSee('Disk');

    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'PVEAPIToken=wais@pve!t=hush'));
});

it('shows LibreNMS readings for other devices', function () {
    $nms = LibrenmsConnection::create(['telco_id' => $this->telco->id, 'base_url' => 'https://nms.test', 'api_token' => 'x', 'api_style' => 'current']);
    $this->asset->update(['librenms_connection_id' => $nms->id, 'librenms_device_id' => 5]);
    Http::fake([
        '*/health/device_processor/9' => Http::response(['status' => 'ok', 'graphs' => [['processor_usage' => 33]]]),
        '*/health/device_processor' => Http::response(['status' => 'ok', 'graphs' => [['sensor_id' => 9, 'desc' => 'core 1']]]),
        '*' => Http::response('', 404),
    ]);
    $this->actingAs($this->agent);

    Livewire::withoutLazyLoading()->test(DeviceHealth::class, ['record' => $this->ticket])->assertSeeInOrder(['CPU core 1', '33%']);
});

it('keeps both panels away from company staff', function (string $component) {
    $this->actingAs(User::factory()->forTelco($this->telco)->create());

    Livewire::withoutLazyLoading()->test($component, ['record' => $this->ticket])->assertForbidden();
})->with(['config history' => ConfigHistory::class, 'device health' => DeviceHealth::class]);

it('never sends a secret over plain HTTP or through a redirect', function () {
    Http::fake(['*' => Http::response('', 302, ['Location' => 'https://evil.test'])]);
    $plain = new ProxmoxClient(($this->connect)('proxmox', ['base_url' => 'http://pve.test']));
    $redirected = new OxidizedClient(($this->connect)('oxidized'));

    expect(fn () => $plain->test())->toThrow(ToolException::class, 'https');
    expect(fn () => $redirected->test())->toThrow(ToolException::class, '302');
    Http::assertSentCount(1);
});

it('asks for the secret again when the address changes', function () {
    $saved = ($this->connect)('proxmox');
    $this->actingAs(User::factory()->role(Role::Admin)->create());
    $form = fn (string $url) => ['base_url' => $url, 'username' => 'wais@pve!t', 'secret' => '', 'is_enabled' => false, 'allow_insecure' => false];

    livewire(EditTelco::class, ['record' => $this->telco->id])->callAction('proxmox', $form('https://evil.test'));
    expect($saved->fresh()->base_url)->toBe('https://proxmox.test');

    livewire(EditTelco::class, ['record' => $this->telco->id])->callAction('proxmox', $form('https://proxmox.test'));
    expect($saved->fresh())->is_enabled->toBeFalse()->secret->toBe('hush');
});

it('lets only admins connect tools', function () {
    $this->actingAs(User::factory()->role(Role::Supervisor)->create());

    livewire(ViewTelco::class, ['record' => $this->telco->id])->assertActionHidden('openProxmox');
    ($this->connect)('proxmox');
    livewire(ViewTelco::class, ['record' => $this->telco->id])->assertActionHasUrl('openProxmox', 'https://proxmox.test');

    // Supervisors edit companies, but not their connections.
    livewire(EditTelco::class, ['record' => $this->telco->id])->assertActionHidden('oxidized')->assertActionHidden('proxmox')->assertDontSee('Their servers we read from');
});
