<?php

namespace App\Services\Cloudflare;

use App\Enums\CloseReason;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\CloudflareHostname;
use App\Models\CloudflareTunnel;
use App\Models\CloudflareZone;
use App\Models\Ticket;
use App\Services\Tickets\TicketService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Copies every domain, subdomain and tunnel from Cloudflare, and works out which tunnel and service each subdomain uses. */
class CloudflareSync
{
    /** Only records that a browser can open. */
    private const TYPES = ['A', 'AAAA', 'CNAME'];

    public function __construct(private CloudflareClient $client, private TicketService $tickets) {}

    /** @return array{at: string, zones: int, hostnames: int, tunnels: int, warnings: list<string>, error: ?string} */
    public function run(): array
    {
        try {
            $result = $this->sync();
        } catch (CloudflareException $e) {
            $result = ['at' => now()->toIso8601String(), 'zones' => 0, 'hostnames' => 0, 'tunnels' => 0, 'warnings' => [], 'error' => $e->getMessage()];
        }

        Cache::forever('cloudflare.sync', $result);

        return $result;
    }

    /** @return array{at: string, zones: int, hostnames: int, tunnels: int, warnings: list<string>, error: ?string} */
    private function sync(): array
    {
        $account = $this->client->accountId();
        $warnings = [];
        [$tunnels, $routes] = $this->tunnels($account, $warnings);
        $zoneIds = [];
        $recordIds = [];

        foreach ($this->client->zones($account) as $data) {
            $zone = CloudflareZone::updateOrCreate(['zone_id' => $data['id']], ['name' => $data['name'], 'status' => $data['status'] ?? null]);
            $zoneIds[] = $zone->id;

            foreach ($this->client->dnsRecords($data['id']) as $record) {
                if (! in_array($record['type'] ?? null, self::TYPES, true)) {
                    continue;
                }

                $name = strtolower($record['name']);
                $tunnel = $this->tunnelFor($record, $tunnels);

                CloudflareHostname::updateOrCreate(['record_id' => $record['id']], [
                    'cloudflare_zone_id' => $zone->id, 'name' => $name, 'type' => $record['type'], 'content' => Str::limit((string) ($record['content'] ?? ''), 490, ''),
                    'proxied' => (bool) ($record['proxied'] ?? false), 'cloudflare_tunnel_id' => $tunnel?->id,
                    'service' => $tunnel ? $this->serviceFor($name, $routes[$tunnel->tunnel_id] ?? []) : null,
                ]);
                $recordIds[] = $record['id'];
            }
        }

        // Gone from Cloudflare, so gone here. Only reached when every list came back whole.
        CloudflareHostname::whereNotIn('record_id', $recordIds)->delete();
        CloudflareZone::whereNotIn('id', $zoneIds)->delete();
        CloudflareHostname::refreshCompanies();

        if ($tunnels !== null) {
            $this->syncTunnelTickets();
        }

        return [
            'at' => now()->toIso8601String(), 'zones' => count($zoneIds), 'hostnames' => count($recordIds), 'tunnels' => $tunnels === null ? CloudflareTunnel::count() : count($tunnels),
            'warnings' => $warnings, 'error' => null,
        ];
    }

    /**
     * Every tunnel, by its Cloudflare ID, and the routes of those set up in Cloudflare.
     *
     * @param  list<string>  $warnings
     * @return array{?array<string, CloudflareTunnel>, array<string, list<array<string, string>>>}
     */
    private function tunnels(string $account, array &$warnings): array
    {
        try {
            $list = $this->client->tunnels($account);
        } catch (CloudflareException $e) {
            if ($e->getCode() !== 403) {
                throw $e;
            }

            $warnings[] = 'Tunnels are missing: give the token the "Cloudflare Tunnel: Read" permission.';

            return [CloudflareTunnel::all()->keyBy('tunnel_id')->all() ?: null, []];
        }

        $tunnels = [];
        $routes = [];

        foreach ($list as $data) {
            $tunnel = CloudflareTunnel::updateOrCreate(['tunnel_id' => $data['id']], [
                'name' => $data['name'], 'status' => $data['status'] ?? null, 'connectors' => count($data['connections'] ?? []),
                'remote_config' => (bool) ($data['remote_config'] ?? false), 'active_at' => $data['conns_active_at'] ?? null,
            ]);
            $tunnels[$data['id']] = $tunnel;

            if ($tunnel->remote_config) {
                try {
                    $routes[$data['id']] = $this->client->routes($account, $data['id']);
                } catch (CloudflareException) {
                    $warnings[] = "Could not read the routes of tunnel {$tunnel->name}.";
                }
            }
        }

        CloudflareTunnel::whereNotIn('tunnel_id', array_keys($tunnels))->delete();

        return [$tunnels, $routes];
    }

    /**
     * Its tunnel: only a CNAME to <tunnel id>.cfargotunnel.com goes through one. A record pointing elsewhere doesn't, whatever the routes say.
     *
     * @param  array<string, mixed>  $record
     * @param  ?array<string, CloudflareTunnel>  $tunnels
     */
    private function tunnelFor(array $record, ?array $tunnels): ?CloudflareTunnel
    {
        if (! $tunnels) {
            return null;
        }

        $content = strtolower((string) ($record['content'] ?? ''));

        return $record['type'] === 'CNAME' && str_ends_with($content, '.cfargotunnel.com') ? ($tunnels[Str::before($content, '.cfargotunnel.com')] ?? null) : null;
    }

    /**
     * Where a tunnel sends this subdomain: the first route that fits, as cloudflared does. Other paths on it are counted.
     *
     * @param  list<array<string, string>>  $rules
     */
    private function serviceFor(string $name, array $rules): ?string
    {
        $matches = collect($rules)->filter(fn (array $rule) => filled($rule['hostname'] ?? null) && filled($rule['service'] ?? null)
            && Str::is(strtolower($rule['hostname']), $name))->values();
        $first = $matches->first(fn (array $rule) => blank($rule['path'] ?? null));

        if ($first === null) {
            return $matches->first()['service'] ?? null;
        }

        $paths = $matches->filter(fn (array $rule) => filled($rule['path'] ?? null) && strtolower($rule['hostname']) === strtolower($first['hostname']))->count();

        return $first['service'].($paths ? " (and {$paths} more by path)" : '');
    }

    /** Opens a ticket when a company's tunnel is down, and notes recovery when it comes back up so staff can resolve it. */
    private function syncTunnelTickets(): void
    {
        $tunnels = CloudflareTunnel::whereNotNull('telco_id')->with(['telco', 'hostnames'])->get();

        foreach ($tunnels as $tunnel) {
            if (! $tunnel->telco?->is_active) {
                continue;
            }

            $existing = Ticket::active()
                ->where('telco_id', $tunnel->telco_id)
                ->where('answers->cloudflare_tunnel_id', $tunnel->id)
                ->first();

            if ($tunnel->status === 'down' && ! $existing) {
                $hostnames = $tunnel->hostnames->pluck('name')->sort()->values();
                $lines = [
                    "Cloudflared tunnel {$tunnel->name} is down (0 active connections).",
                    $tunnel->active_at ? 'Last active: '.$tunnel->active_at->copy()->timezone(config('app.display_timezone', 'Asia/Manila'))->format('M j, Y g:i A') : null,
                    $hostnames->isNotEmpty() ? 'Subdomains affected: '.$hostnames->take(10)->implode(', ').($hostnames->count() > 10 ? ' (+'.($hostnames->count() - 10).' more)' : '') : null,
                    $tunnel->dashboardUrl() ? 'Cloudflare dashboard: '.$tunnel->dashboardUrl() : null,
                ];

                $this->tickets->create([
                    'telco_id' => $tunnel->telco_id,
                    'contact_name' => 'Cloudflare',
                    'severity' => Severity::S2,
                    'subject' => "Cloudflared tunnel down: {$tunnel->name}",
                    'description' => collect($lines)->filter()->implode("\n"),
                    'answers' => ['cloudflare_tunnel_id' => $tunnel->id],
                ], TicketSource::Staff, null);
            } elseif ($tunnel->isUp() && $existing) {
                $connections = $tunnel->connectors.' '.Str::plural('connection', $tunnel->connectors);
                $this->tickets->reply(
                    $existing,
                    null,
                    "Cloudflared tunnel {$tunnel->name} is back up ({$connections}). Ticket resolved automatically.",
                    true,
                    TicketSource::Staff,
                );
                $this->tickets->changeStatus($existing, TicketStatus::Resolved, null, CloseReason::Recovered);
            }
        }
    }
}
