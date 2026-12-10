<?php

namespace App\Services\Tools;

use App\Models\Asset;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;

/** VM and container health, their tasks and logs, and each VM's newest backup. */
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

    /**
     * Every VM and container, and the servers they run on. Templates are left out.
     *
     * @return array{guests: list<array<string, mixed>>, nodes: list<array{name: string, online: bool}>}
     */
    public function overview(): array
    {
        $resources = collect($this->data('cluster/resources'))->filter(fn ($item) => is_array($item));
        $nodes = $resources->where('type', 'node')->map(fn (array $node) => ['name' => (string) ($node['node'] ?? '?'), 'online' => ($node['status'] ?? null) === 'online'])->sortBy('name')->values();
        $offline = $nodes->reject(fn (array $node) => $node['online'])->pluck('name');

        $guests = $resources->whereIn('type', ['qemu', 'lxc'])->reject(fn (array $guest) => ! empty($guest['template']))
            ->map(fn (array $guest) => [
                'vmid' => (int) ($guest['vmid'] ?? 0),
                'name' => (string) ($guest['name'] ?? 'VM '.($guest['vmid'] ?? '?')),
                'kind' => $guest['type'] === 'lxc' ? 'CT' : 'VM',
                'node' => (string) ($guest['node'] ?? ''),
                'status' => (string) ($guest['status'] ?? 'unknown'),
                'ha' => $guest['hastate'] ?? null,
                'lock' => $guest['lock'] ?? null,
                'uptime' => (int) ($guest['uptime'] ?? 0),
                'cpu' => isset($guest['cpu']) ? round($guest['cpu'] * 100, 1) : null,
                'memory' => ($guest['maxmem'] ?? 0) > 0 && ($guest['mem'] ?? 0) > 0 ? round($guest['mem'] / $guest['maxmem'] * 100) : null,
                'node_offline' => $offline->contains($guest['node'] ?? null),
            ])->values();

        return ['guests' => $guests->all(), 'nodes' => $nodes->all()];
    }

    /**
     * The newest tasks across the cluster, such as starts, stops and backups, newest first.
     *
     * @return list<array{upid: string, node: string, type: string, vmid: ?int, user: string, started: ?Carbon, ended: ?Carbon, status: ?string}>
     */
    public function tasks(): array
    {
        return collect($this->data('cluster/tasks'))->filter(fn ($task) => is_array($task) && is_string($task['upid'] ?? null))
            ->map(fn (array $task) => [
                'upid' => $task['upid'],
                'node' => (string) ($task['node'] ?? ''),
                'type' => (string) ($task['type'] ?? ''),
                'vmid' => is_numeric($task['id'] ?? null) ? (int) $task['id'] : null,
                'user' => (string) ($task['user'] ?? ''),
                'started' => isset($task['starttime']) ? Carbon::createFromTimestamp((int) $task['starttime']) : null,
                'ended' => isset($task['endtime']) ? Carbon::createFromTimestamp((int) $task['endtime']) : null,
                // Empty while it runs, OK when it worked, and otherwise the reason it failed.
                'status' => isset($task['status']) ? (string) $task['status'] : null,
            ])->sortByDesc('started')->values()->all();
    }

    /** @return list<string> the lines one task wrote */
    public function taskLog(string $upid): array
    {
        // UPID:node:pid:pstart:starttime:type:id:user:
        if (! preg_match('/^UPID:([A-Za-z0-9.-]+):[0-9A-Fa-f]{8}:[0-9A-Fa-f]{8}:[0-9A-Fa-f]{8}:[A-Za-z0-9_-]+:[^:\/]*:[^:\/]+:$/', $upid, $match)) {
            throw new ToolException('That is not a Proxmox task.');
        }

        return collect($this->data('nodes/'.rawurlencode($match[1]).'/tasks/'.rawurlencode($upid).'/log', ['limit' => 1000]))
            ->map(fn ($line) => is_array($line) ? (string) ($line['t'] ?? '') : '')->values()->all();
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
