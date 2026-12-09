<?php

namespace App\Services\LibreNms;

use App\Models\LibrenmsConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Reads one telco's LibreNMS. Only ever sends GET requests. */
class LibreNmsClient
{
    /** Current servers: Bearer token and /faults. Older ones: X-Auth-Token and /alerts. */
    private const STYLES = ['current', 'legacy'];

    /** alert, acknowledged, worse, better, changed: everything except recovered. */
    private const OPEN_STATES = [1, 2, 3, 4, 5];

    /** The graphs worth showing, in order. */
    public const GRAPHS = [
        'device_bits' => 'Traffic', 'device_processor' => 'Processor', 'device_mempool' => 'Memory', 'device_storage' => 'Disk',
        'device_icmp_perf' => 'Ping', 'device_ping_perf' => 'Ping', 'device_temperature' => 'Temperature', 'device_uptime' => 'Uptime',
    ];

    public const LOGS = ['eventlog' => 'Events', 'syslog' => 'System log'];

    private const MAX_GRAPH_BYTES = 3 * 1024 * 1024;

    public function __construct(private LibrenmsConnection $connection) {}

    /** Finds which API form this server speaks and remembers it. */
    public function connect(): void
    {
        foreach (self::STYLES as $style) {
            try {
                $this->rows($this->get($this->alertPath($style), ['state' => 1], $style), ['alerts', 'faults']);
                $this->connection->forceFill(['api_style' => $style])->save();

                return;
            } catch (LibreNmsException $e) {
                $wrongStyle = in_array($e->status, [400, 401, 403, 404], true);

                if (! $wrongStyle || $style === 'legacy') {
                    throw $e;
                }
            }
        }
    }

    /**
     * Every alert that has not recovered. Throws rather than return a partial list,
     * because a missing alert is treated as recovered.
     *
     * @return array<int, array<string, mixed>> keyed by alert ID
     */
    public function openAlerts(): array
    {
        if (! $this->connection->api_style) {
            $this->connect();
        }

        $alerts = [];

        foreach (self::OPEN_STATES as $state) {
            try {
                $body = $this->get($this->alertPath($this->connection->api_style), ['state' => $state]);
            } catch (LibreNmsException $e) {
                // Some versions reject states beyond acknowledged, and so cannot list any.
                if ($state > 2 && in_array($e->status, [400, 404, 422], true)) {
                    continue;
                }

                throw $e;
            }

            foreach ($this->rows($body, ['alerts', 'faults']) as $alert) {
                if (! isset($alert['id'], $alert['device_id'], $alert['rule_id'])) {
                    throw new LibreNmsException('LibreNMS sent an alert without an ID.');
                }

                if ((int) ($alert['state'] ?? $state) !== 0) {
                    $alerts[(int) $alert['id']] = $alert;
                }
            }
        }

        return $alerts;
    }

    /** @return array<int, array{name: ?string, severity: ?string}> keyed by rule ID */
    public function rules(): array
    {
        return collect($this->rows($this->get('rules'), ['rules']))
            ->mapWithKeys(fn (array $r) => [(int) $r['id'] => ['name' => $r['name'] ?? null, 'severity' => $r['severity'] ?? null]])
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public function devices(): array
    {
        return $this->rows($this->get('devices', ['type' => 'all']), ['devices']);
    }

    /** @return list<array<string, mixed>> */
    public function locations(): array
    {
        try {
            return $this->rows($this->get('resources/locations'), ['locations']);
        } catch (LibreNmsException $e) {
            if ($e->status === 404) {
                return [];
            }

            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    public function outages(int $deviceId): array
    {
        return $this->rows($this->get("devices/{$deviceId}/outages"), ['outages']);
    }

    /** @return list<array<string, mixed>> */
    public function availability(int $deviceId): array
    {
        return $this->rows($this->get("devices/{$deviceId}/availability"), ['availability']);
    }

    /**
     * How full its processors, memory and disks are, a few of each.
     *
     * @return list<array{name: string, percent: float}>
     */
    public function usage(int $deviceId): array
    {
        $found = [];

        foreach (['processor' => 'CPU', 'mempool' => 'Memory', 'storage' => 'Disk'] as $kind => $label) {
            try {
                $sensors = array_slice($this->rows($this->get("devices/{$deviceId}/health/device_{$kind}"), ['graphs']), 0, 3);

                foreach ($sensors as $sensor) {
                    $detail = $this->rows($this->get("devices/{$deviceId}/health/device_{$kind}/".(int) ($sensor['sensor_id'] ?? 0)), ['graphs'])[0] ?? [];
                    $percent = $detail[$kind === 'processor' ? 'processor_usage' : "{$kind}_perc"] ?? null;

                    if (is_numeric($percent)) {
                        $name = (string) ($sensor['desc'] ?? '');
                        $found[] = ['name' => trim("{$label} ".mb_substr($name, 0, 40)), 'percent' => (float) $percent];
                    }
                }
            } catch (LibreNmsException $e) {
                // Plenty of devices have no such reading. An unreachable server is not worth asking again.
                if ($e->status === null) {
                    throw $e;
                }
            }
        }

        return $found;
    }

    /** Which graphs this device has. @return array<string, string> type => label */
    public function graphs(int $deviceId): array
    {
        // Not listed by every version, but nearly every device has it.
        $found = ['device_bits'];

        foreach (['graphs', 'health'] as $list) {
            try {
                $found = [...$found, ...array_column($this->rows($this->get("devices/{$deviceId}/{$list}"), ['graphs']), 'name')];
            } catch (LibreNmsException $e) {
                // Plenty of devices have none. An unreachable server or a refused token is worth saying.
                if (! in_array($e->status, [400, 404], true)) {
                    throw $e;
                }
            }
        }

        // The last two are the new and old names of the same thing.
        return array_unique(array_intersect_key(self::GRAPHS, array_flip(array_filter($found, 'is_string'))));
    }

    /** @return array{data: string, type: string} */
    public function graph(int $deviceId, string $type, int $days, int $width, int $height): array
    {
        $response = $this->send("devices/{$deviceId}/{$type}", ['from' => now()->subDays($days)->timestamp, 'to' => now()->timestamp, 'width' => $width, 'height' => $height]);
        $mime = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));

        if (! in_array($mime, ['image/png', 'image/svg+xml', 'image/gif'], true) || strlen($response->body()) > self::MAX_GRAPH_BYTES) {
            throw new LibreNmsException('LibreNMS sent something that is not a graph.', $response->status());
        }

        return ['data' => $response->body(), 'type' => $mime];
    }

    /**
     * What a device has logged, newest first.
     *
     * @return list<array{at: string, source: string, message: string, level: ?string}> Times are the server's own.
     */
    public function logs(int $deviceId, string $kind, int $limit): array
    {
        try {
            $rows = $this->rows($this->get("logs/{$kind}/{$deviceId}", ['limit' => $limit, 'sortorder' => 'DESC']), ['logs']);
        } catch (LibreNmsException $e) {
            throw $e->status === 403 ? new LibreNmsException('The LibreNMS user we use is not allowed to read logs.', 403) : $e;
        }

        return array_map(fn (array $row) => [
            'at' => (string) ($row['datetime'] ?? $row['timestamp'] ?? ''),
            'source' => (string) ($row['program'] ?? ($row['type'] ?? '')),
            'message' => mb_substr((string) ($row['message'] ?? $row['msg'] ?? ''), 0, 1000),
            'level' => $this->level($kind === 'eventlog' ? (string) ($row['severity'] ?? '') : strtolower((string) ($row['priority'] ?? ''))),
        ], $rows);
    }

    /** Events use numbers, where 5 is the worst. The system log uses words. */
    private function level(string $level): ?string
    {
        return match (true) {
            in_array($level, ['5', 'emerg', 'emergency', 'alert', 'crit', 'critical', 'err', 'error'], true) => 'Error',
            in_array($level, ['4', 'warn', 'warning'], true) => 'Warning',
            default => null,
        };
    }

    private function alertPath(string $style): string
    {
        return $style === 'legacy' ? 'alerts' : 'faults';
    }

    /** @return array<string, mixed> */
    private function get(string $path, array $query = [], ?string $style = null): array
    {
        $body = $this->send($path, $query, $style)->json();

        if (! is_array($body) || ($body['status'] ?? 'ok') !== 'ok') {
            throw new LibreNmsException('That address did not answer like a LibreNMS API.');
        }

        return $body;
    }

    private function send(string $path, array $query = [], ?string $style = null): Response
    {
        $style ??= $this->connection->api_style;
        $token = $this->connection->api_token;

        $request = Http::acceptJson()
            ->connectTimeout(4)
            ->timeout(8)
            // A redirect could carry the token to another server.
            ->withOptions(['allow_redirects' => false]);
        $request = $style === 'legacy' ? $request->withHeaders(['X-Auth-Token' => $token]) : $request->withToken($token);

        try {
            $response = $request->get($this->url($path), $query);
        } catch (ConnectionException) {
            throw new LibreNmsException('Could not reach the LibreNMS server.');
        }

        if (! $response->successful()) {
            throw new LibreNmsException(match ($response->status()) {
                401, 403 => 'LibreNMS rejected the API token.',
                301, 302, 303, 307, 308 => 'LibreNMS redirected the request. Check that the URL is exact, including https.',
                default => "LibreNMS answered with HTTP {$response->status()}.",
            }, $response->status());
        }

        return $response;
    }

    private function url(string $path): string
    {
        $base = rtrim($this->connection->base_url, '/');
        $scheme = parse_url($base, PHP_URL_SCHEME);

        if ($scheme !== 'https' && ! ($scheme === 'http' && $this->connection->allow_http)) {
            throw new LibreNmsException('The LibreNMS URL must start with https, unless plain HTTP is allowed for this connection.');
        }

        return "{$base}/api/v0/{$path}";
    }

    /**
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    private function rows(array $body, array $keys): array
    {
        foreach ($keys as $key) {
            if (is_array($body[$key] ?? null)) {
                return array_values(array_filter($body[$key], 'is_array'));
            }
        }

        throw new LibreNmsException('LibreNMS sent an answer we could not read.');
    }
}
