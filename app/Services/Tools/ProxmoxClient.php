<?php

namespace App\Services\Tools;

use App\Models\Asset;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/** Virtual machine health and its newest backup. */
class ProxmoxClient extends ToolClient
{
    private const MAX_STORAGES = 4;

    public function test(): void
    {
        $this->data('cluster/resources', ['type' => 'vm']);
    }

    /** @return ?array{running: bool, cpu: ?float, memory: ?float, disk: ?float, backup: ?Carbon} null when there is no such VM */
    public function status(Asset $asset): ?array
    {
        $names = collect([$asset->name, $asset->hostname, str((string) $asset->hostname)->before('.')->value()])->filter()->map(fn (string $name) => strtolower($name));
        $vm = collect($this->data('cluster/resources', ['type' => 'vm']))
            ->first(fn ($vm) => is_array($vm) && $names->contains(strtolower((string) ($vm['name'] ?? ''))));

        if (! $vm || ! isset($vm['vmid'], $vm['node'])) {
            return null;
        }

        $share = fn (string $used, string $total) => ($vm[$total] ?? 0) > 0 && ($vm[$used] ?? 0) > 0 ? round($vm[$used] / $vm[$total] * 100, 1) : null;

        return [
            'running' => ($vm['status'] ?? null) === 'running',
            'cpu' => isset($vm['cpu']) ? round($vm['cpu'] * 100, 1) : null,
            'memory' => $share('mem', 'maxmem'),
            // Proxmox can't see inside a full VM's disk, and reports zero.
            'disk' => $share('disk', 'maxdisk'),
            'backup' => $this->newestBackup((string) $vm['node'], (int) $vm['vmid']),
        ];
    }

    /** The username is the token's ID, such as wais@pve!tickets. */
    protected function signIn(PendingRequest $request): PendingRequest
    {
        return $request->withHeaders(['Authorization' => "PVEAPIToken={$this->connection->username}={$this->connection->secret}"]);
    }

    private function newestBackup(string $node, int $vmid): ?Carbon
    {
        $node = rawurlencode($node);
        $newest = collect($this->data("nodes/{$node}/storage", ['content' => 'backup', 'enabled' => 1]))
            ->pluck('storage')->filter()->take(self::MAX_STORAGES)
            ->flatMap(fn (string $storage) => rescue(fn () => $this->data("nodes/{$node}/storage/".rawurlencode($storage).'/content', ['content' => 'backup', 'vmid' => $vmid]), [], false))
            ->max('ctime');

        return $newest ? Carbon::createFromTimestamp((int) $newest) : null;
    }

    /** @return list<mixed> */
    private function data(string $path, array $query = []): array
    {
        $body = $this->get("api2/json/{$path}", $query);

        return is_array($body['data'] ?? null) ? $body['data'] : throw new ToolException('The server sent an answer we could not read.');
    }
}
