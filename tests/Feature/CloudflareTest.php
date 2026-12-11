<?php

use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketStatus;
use App\Filament\Admin\Pages\Tunnels;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\DomainsRelationManager;
use App\Models\CloudflareHostname;
use App\Models\CloudflareTunnel;
use App\Models\CloudflareZone;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Cloudflare\CloudflareSync;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

const TUNNEL = 'f70ff985-a4ef-4643-bbbc-4a0ed4fc8415';

beforeEach(function () {
    config(['app.require_staff_mfa' => false, 'services.cloudflare.token' => 'cf-token', 'services.cloudflare.account_id' => null]);
    Http::preventStrayRequests();
    Filament::setCurrentPanel('admin');
    $this->admin = User::factory()->role(Role::Admin)->create();
    $this->bits = Telco::factory()->create(['name' => 'Bits Fiber', 'code' => 'BITS']);
    $this->records = [
        ['id' => 'r1', 'type' => 'CNAME', 'name' => 'pve.bitsfiber.ph', 'content' => TUNNEL.'.cfargotunnel.com', 'proxied' => true],
        ['id' => 'r2', 'type' => 'A', 'name' => 'mail.bitsfiber.ph', 'content' => '203.0.113.10', 'proxied' => false],
        ['id' => 'r3', 'type' => 'TXT', 'name' => 'bitsfiber.ph', 'content' => 'v=spf1 -all'],
        ['id' => 'r4', 'type' => 'CNAME', 'name' => 'nms.bitsfiber.ph', 'content' => TUNNEL.'.cfargotunnel.com', 'proxied' => true],
    ];
    $this->tunnelsStatus = 200;
    $this->fake = fn () => Http::fake(function (Request $request) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $page = fn (array $items) => Http::response(['success' => true, 'result' => $items, 'result_info' => ['page' => 1, 'total_pages' => 1]]);

        return match (true) {
            $request->method() !== 'GET' => Http::response([], 405),
            $request->header('Authorization')[0] !== 'Bearer cf-token' => Http::response(['success' => false], 401),
            str_ends_with($path, '/accounts') => $page([['id' => 'acc1', 'name' => 'WAIS']]),
            str_ends_with($path, '/zones') => $page([['id' => 'z1', 'name' => 'bitsfiber.ph', 'status' => 'active']]),
            str_ends_with($path, '/zones/z1/dns_records') => $page($this->records),
            str_ends_with($path, '/cfd_tunnel') => $this->tunnelsStatus === 200
                ? $page([['id' => TUNNEL, 'name' => 'bits-core', 'status' => 'healthy', 'connections' => [[], []], 'remote_config' => true, 'conns_active_at' => now()->toIso8601String()]])
                : Http::response(['success' => false], $this->tunnelsStatus),
            str_contains($path, '/configurations') => Http::response(['success' => true, 'result' => ['config' => ['ingress' => [
                ['hostname' => 'pve.bitsfiber.ph', 'service' => 'https://10.0.0.5:8006'],
                ['hostname' => '*.bitsfiber.ph', 'service' => 'http://10.0.0.9:80'],
                ['service' => 'http_status:404'],
            ]]]]),
            default => Http::response([], 404),
        };
    });
});

it('pulls every subdomain and works out the tunnel and service behind it', function () {
    ($this->fake)();

    $result = app(CloudflareSync::class)->run();

    expect($result)->toMatchArray(['zones' => 1, 'hostnames' => 3, 'tunnels' => 1, 'error' => null]);
    $pve = CloudflareHostname::firstWhere('name', 'pve.bitsfiber.ph');
    expect($pve->tunnel->name)->toBe('bits-core')->and($pve->service)->toBe('https://10.0.0.5:8006')->and($pve->url())->toBe('https://pve.bitsfiber.ph')
        ->and(CloudflareHostname::firstWhere('name', 'nms.bitsfiber.ph')->service)->toBe('http://10.0.0.9:80')
        ->and(CloudflareHostname::firstWhere('name', 'mail.bitsfiber.ph'))->cloudflare_tunnel_id->toBeNull()->target()->toBe('203.0.113.10')
        ->and(CloudflareTunnel::sole())->connectors->toBe(2)->statusLabel()->toBe('Up');
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');

    // Gone from Cloudflare, gone here.
    $this->records = array_slice($this->records, 0, 2);
    app(CloudflareSync::class)->run();
    expect(CloudflareHostname::pluck('name')->sort()->values()->all())->toBe(['mail.bitsfiber.ph', 'pve.bitsfiber.ph']);
});

it('still lists domains when the token cannot read tunnels', function () {
    $this->tunnelsStatus = 403;
    ($this->fake)();

    $result = app(CloudflareSync::class)->run();

    expect($result['hostnames'])->toBe(3)->and($result['warnings'][0])->toContain('Cloudflare Tunnel: Read')
        ->and(CloudflareHostname::whereNotNull('cloudflare_tunnel_id')->count())->toBe(0);
});

it('links subdomains to a company through their tunnel, or else their domain', function () {
    ($this->fake)();
    app(CloudflareSync::class)->run();
    $other = Telco::factory()->create(['name' => 'Islanet']);
    $this->actingAs($this->admin);
    $tunnel = CloudflareTunnel::sole();

    livewire(Tunnels::class)->assertSee('bits-core')->assertDontSee('pve.bitsfiber.ph')
        ->callAction('suggest');
    expect($tunnel->fresh()->telco_id)->toBe($this->bits->id)
        ->and(CloudflareHostname::firstWhere('name', 'pve.bitsfiber.ph')->telco_id)->toBe($this->bits->id);

    livewire(Tunnels::class)->call('updateTableColumnState', 'telco_id', (string) $tunnel->id, $other->id);
    expect(CloudflareHostname::firstWhere('name', 'pve.bitsfiber.ph')->telco_id)->toBe($other->id);

    livewire(Tunnels::class)->callAction('domains', ['zones' => [CloudflareZone::sole()->id => $this->bits->id]]);
    expect(CloudflareHostname::firstWhere('name', 'mail.bitsfiber.ph')->telco_id)->toBe($this->bits->id);

    livewire(DomainsRelationManager::class, ['ownerRecord' => $other, 'pageClass' => ViewTelco::class])
        ->assertCanSeeTableRecords(CloudflareHostname::where('telco_id', $other->id)->get())->assertSee('https://10.0.0.5:8006')->assertDontSee('mail.bitsfiber.ph');
});

it('suggests the company a tunnel or domain is named after', function () {
    $telcos = collect([$this->bits, Telco::factory()->create(['name' => 'Islanet Telecom', 'code' => 'ISL'])]);

    expect(Tunnels::suggest('bits-core-tunnel', $telcos))->toBe($this->bits->id)
        ->and(Tunnels::suggest('islanet.ph', $telcos))->toBe($telcos[1]->id)
        ->and(Tunnels::suggest('office', $telcos))->toBeNull();
});

it('lets only admins link tunnels, and only our team see a company\'s subdomains', function () {
    ($this->fake)();
    app(CloudflareSync::class)->run();
    CloudflareTunnel::query()->update(['telco_id' => $this->bits->id]);
    CloudflareHostname::refreshCompanies();

    $this->actingAs(User::factory()->role(Role::Agent)->create())->get(Tunnels::getUrl())->assertForbidden();
    expect(DomainsRelationManager::canViewForRecord($this->bits, ViewTelco::class))->toBeTrue();

    $this->actingAs(User::factory()->forTelco($this->bits, Role::TelcoManager)->create())->get(Tunnels::getUrl())->assertForbidden();
});

it('links tunnels directly to Cloudflare and shows Cloudflared status on the company overview', function () {
    ($this->fake)();
    app(CloudflareSync::class)->run();
    $tunnel = CloudflareTunnel::sole();
    $tunnel->update(['telco_id' => $this->bits->id]);
    CloudflareHostname::refreshCompanies();

    $expectedUrl = 'https://one.dash.cloudflare.com/acc1/networks/tunnels/cfd_tunnel/'.TUNNEL.'/edit';
    expect($tunnel->dashboardUrl())->toBe($expectedUrl);

    $this->actingAs($this->admin);
    livewire(DomainsRelationManager::class, ['ownerRecord' => $this->bits, 'pageClass' => ViewTelco::class])
        ->assertSee('Open in Cloudflare')
        ->assertSeeHtml($expectedUrl);

    livewire(ViewTelco::class, ['record' => $this->bits->id])
        ->assertSee('Cloudflared')
        ->assertSee('Up')
        ->assertSeeHtml($expectedUrl);
});

it('opens a ticket when a linked cloudflared tunnel goes down and keeps it open until resolved', function () {
    $tunnelStatus = 'down';
    $connections = [];
    Http::fake(function (Request $request) use (&$tunnelStatus, &$connections) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $page = fn (array $items) => Http::response(['success' => true, 'result' => $items, 'result_info' => ['page' => 1, 'total_pages' => 1]]);

        return match (true) {
            str_ends_with($path, '/accounts') => $page([['id' => 'acc1', 'name' => 'WAIS']]),
            str_ends_with($path, '/zones') => $page([['id' => 'z1', 'name' => 'bitsfiber.ph', 'status' => 'active']]),
            str_ends_with($path, '/zones/z1/dns_records') => $page($this->records),
            str_ends_with($path, '/cfd_tunnel') => $page([['id' => TUNNEL, 'name' => 'bits-core', 'status' => $tunnelStatus, 'connections' => $connections, 'remote_config' => true, 'conns_active_at' => now()->toIso8601String()]]),
            str_contains($path, '/configurations') => Http::response(['success' => true, 'result' => ['config' => ['ingress' => []]]]),
            default => Http::response([], 404),
        };
    });

    // First sync creates the tunnel record; link it to the company.
    app(CloudflareSync::class)->run();
    expect(Ticket::count())->toBe(0);

    CloudflareTunnel::sole()->update(['telco_id' => $this->bits->id]);
    app(CloudflareSync::class)->run();
    app(CloudflareSync::class)->run();

    $ticket = Ticket::sole();
    expect($ticket->telco_id)->toBe($this->bits->id)
        ->and($ticket->severity)->toBe(Severity::S2)
        ->and($ticket->subject)->toBe('Cloudflared tunnel down: bits-core')
        ->and($ticket->description)->toContain('0 active connections', 'pve.bitsfiber.ph', 'one.dash.cloudflare.com/acc1/networks/tunnels/cfd_tunnel/'.TUNNEL.'/edit')
        ->and($ticket->status)->toBe(TicketStatus::New);

    // Company overview reflects the down tunnel.
    $this->actingAs($this->admin);
    livewire(ViewTelco::class, ['record' => $this->bits->id])->assertSee('Cloudflared')->assertSee('Down');

    // Tunnel recovers: adds one internal note, leaves ticket open so staff must resolve it.
    $tunnelStatus = 'healthy';
    $connections = [[], []];
    app(CloudflareSync::class)->run();
    app(CloudflareSync::class)->run();

    expect($ticket->fresh()->status->isActive())->toBeTrue()
        ->and($ticket->messages()->where('is_internal', true)->count())->toBe(1)
        ->and($ticket->messages()->sole()->body)->toContain('back up (2 connections)');
});
