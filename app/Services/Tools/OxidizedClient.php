<?php

namespace App\Services\Tools;

use App\Models\Asset;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Router config history, with passwords and keys hidden. */
class OxidizedClient extends ToolClient
{
    public function test(): void
    {
        $this->get('nodes.json');
    }

    /** @return list<array{oid: string, at: ?Carbon}> newest first, or empty when Oxidized doesn't back up this device */
    public function versions(Asset $asset, int $limit = 6): array
    {
        $node = $this->node($asset);

        if (! $node) {
            return [];
        }

        return collect($this->get('node/version.json', ['node_full' => $node['full']]))
            ->filter(fn ($version) => is_array($version) && $this->validOid($version['oid'] ?? null))
            ->take($limit)
            ->map(fn (array $version) => ['oid' => $version['oid'], 'at' => rescue(fn () => Carbon::parse($version['time'] ?? $version['date']), null, false)])
            ->values()->all();
    }

    /** What this version changed from the one before. @return list<string> */
    public function changes(Asset $asset, string $oid): array
    {
        $node = $this->node($asset);

        if (! $node || ! $this->validOid($oid)) {
            throw new ToolException('That version is not available.');
        }

        $lines = $this->get('node/version/diffs', array_filter(['node' => $node['name'], 'group' => $node['group'], 'oid' => $oid, 'format' => 'json']));

        return collect($lines)->filter(fn ($line) => is_string($line))->take(400)
            ->map(fn (string $line) => self::hideSecrets(rtrim($line, "\r\n")))->values()->all();
    }

    /** Config lines are shown to every agent, so anything that unlocks something is blanked out. */
    public static function hideSecrets(string $line): string
    {
        $words = '[\w-]*(?:password|passwd|passphrase|secret|pre-shared-key|private-key|psk|token|wpa2?-key|auth-key|encryption-key|key-string|community)[\w-]*';

        // RouterOS style: password="abc"
        $line = preg_replace('/\b('.$words.')(\s*[=:]\s*)("(?:[^"\\\\]|\\\\.)*"|\S+)/i', '$1$2[hidden]', $line);
        // Cisco and Linux style: secret 5 abc
        $line = preg_replace('/\b('.$words.')(\s+)(?!\s*[=:])(?!\[hidden\]).+$/i', '$1$2[hidden]', $line);

        // RouterOS keeps SNMP communities under their name.
        return preg_replace('/^([ +-]*\/?snmp community\b.*?\bname=)("[^"]*"|\S+)/i', '$1[hidden]', $line);
    }

    protected function signIn(PendingRequest $request): PendingRequest
    {
        return filled($this->connection->username) ? $request->withBasicAuth($this->connection->username, (string) $this->connection->secret) : $request;
    }

    /** @return ?array{name: string, group: ?string, full: string} */
    private function node(Asset $asset): ?array
    {
        $nodes = Cache::remember("oxidized-nodes:{$this->connection->id}", 600, fn () => collect($this->get('nodes.json'))
            ->filter(fn ($node) => is_array($node) && filled($node['name'] ?? null))
            ->map(fn (array $node) => ['name' => (string) $node['name'], 'group' => ($node['group'] ?? null) === 'default' ? null : ($node['group'] ?? null), 'ip' => $node['ip'] ?? null, 'full' => (string) ($node['full_name'] ?? $node['name'])])
            ->values()->all());

        // An exact name first: two devices can share an address behind different VPNs.
        foreach ([$asset->hostname, $asset->name, $asset->ip] as $wanted) {
            foreach ($nodes as $node) {
                if (filled($wanted) && (strcasecmp($node['name'], $wanted) === 0 || $node['ip'] === $wanted)) {
                    return $node;
                }
            }
        }

        return null;
    }

    private function validOid(mixed $oid): bool
    {
        return is_string($oid) && preg_match('/^[0-9a-f]{7,64}$/', $oid) === 1;
    }
}
