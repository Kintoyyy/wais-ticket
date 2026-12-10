<?php

namespace App\Livewire;

use App\Models\Telco;
use App\Models\ToolConnection;
use App\Services\Tools\ProxmoxClient;
use App\Services\Tools\ToolException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/** Every VM and container a company runs on Proxmox, whether each is healthy, and the newest tasks with their logs. Staff only. */
class ProxmoxOverview extends Component
{
    /** Long enough that several of us opening the page doesn't hammer their server. */
    private const CACHE_SECONDS = 30;

    private const TASKS_SHOWN = 25;

    /** What Proxmox calls its tasks, in plain words. */
    private const TASK_NAMES = [
        'qmstart' => 'Start', 'vzstart' => 'Start', 'qmstop' => 'Stop', 'vzstop' => 'Stop', 'qmshutdown' => 'Shut down', 'vzshutdown' => 'Shut down',
        'qmreboot' => 'Restart', 'vzreboot' => 'Restart', 'qmreset' => 'Reset', 'qmsuspend' => 'Pause', 'qmresume' => 'Resume', 'vzsuspend' => 'Pause', 'vzresume' => 'Resume',
        'vzdump' => 'Backup', 'qmrestore' => 'Restore', 'vzrestore' => 'Restore', 'qmigrate' => 'Move', 'vzmigrate' => 'Move', 'qmclone' => 'Copy', 'vzclone' => 'Copy',
        'qmcreate' => 'Create', 'vzcreate' => 'Create', 'qmdestroy' => 'Delete', 'vzdestroy' => 'Delete', 'qmsnapshot' => 'Snapshot', 'vzsnapshot' => 'Snapshot',
        'qmrollback' => 'Roll back', 'vzrollback' => 'Roll back', 'qmdelsnapshot' => 'Remove snapshot', 'vzdelsnapshot' => 'Remove snapshot',
        'startall' => 'Start all', 'stopall' => 'Stop all', 'aptupdate' => 'Check for updates', 'imgcopy' => 'Copy disk', 'move_volume' => 'Move disk',
        'qmconfig' => 'Change settings', 'vncproxy' => 'Console', 'vncshell' => 'Console', 'termproxy' => 'Console', 'spiceproxy' => 'Console',
    ];

    #[Locked]
    public int $telcoId;

    /** Show only this VM's tasks. */
    public ?int $vmid = null;

    #[Locked]
    public ?string $openTask = null;

    /** @var list<string> */
    #[Locked]
    public array $log = [];

    public static function taskName(string $type): string
    {
        return self::TASK_NAMES[$type] ?? $type;
    }

    public function mount(Telco $record): void
    {
        $this->telcoId = $record->id;
    }

    public function refresh(): void
    {
        Cache::forget($this->cacheKey());
    }

    public function showTasksFor(?int $vmid): void
    {
        $this->vmid = $this->vmid === $vmid ? null : $vmid;
    }

    public function showLog(string $upid): void
    {
        $task = collect($this->read()['tasks'] ?? [])->firstWhere('upid', $upid);
        abort_unless($task !== null, 404);

        try {
            $this->log = $this->client()->taskLog($upid);
        } catch (ToolException $e) {
            $this->log = ["Could not read the log: {$e->getMessage()}"];
        }

        $this->openTask = $upid;
        $this->dispatch('open-modal', id: "proxmox-log-{$this->getId()}");
    }

    public function placeholder(): string
    {
        return '<div style="font-size:.875rem;opacity:.7">Asking Proxmox…</div>';
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);
        $data = $this->read();
        $guests = collect($data['guests'] ?? []);
        $tasks = collect($data['tasks'] ?? [])->map(fn (array $task) => [
            ...$task,
            'started' => $task['started'] ? Carbon::createFromTimestamp($task['started']) : null,
            'ended' => $task['ended'] ? Carbon::createFromTimestamp($task['ended']) : null,
        ]);
        $guests = $guests->map(fn (array $guest) => [...$guest, ...$this->health($guest, $tasks)])
            ->sortBy([['rank', 'asc'], ['name', 'asc']])->values();
        $names = $guests->pluck('name', 'vmid');
        $shown = $tasks->when($this->vmid, fn (Collection $all) => $all->where('vmid', $this->vmid))->take(self::TASKS_SHOWN)
            ->map(fn (array $task) => [...$task, 'what' => self::TASK_NAMES[$task['type']] ?? $task['type'], 'guest' => $task['vmid'] ? ($names[$task['vmid']] ?? "ID {$task['vmid']}") : null, 'failed' => $this->hasFailed($task)]);

        return view('livewire.proxmox-overview', [
            'error' => $data['error'] ?? null,
            'checkedAt' => isset($data['at']) ? now()->setTimestamp($data['at']) : null,
            'guests' => $guests,
            'nodes' => collect($data['nodes'] ?? []),
            // Proxmox leaves out what the token may not see, so an empty list usually means missing permissions.
            'tokenId' => $guests->isEmpty() && ! isset($data['error'])
                ? ToolConnection::where(['telco_id' => $this->telcoId, 'kind' => ToolConnection::PROXMOX])->value('username')
                : null,
            'counts' => ['problem' => $guests->where('rank', 0)->count(), 'stopped' => $guests->where('rank', 1)->count(), 'running' => $guests->where('rank', 2)->count()],
            'tasks' => $shown,
            'filteredName' => $this->vmid ? ($names[$this->vmid] ?? "ID {$this->vmid}") : null,
            'logTitle' => ($open = $this->openTask ? $tasks->firstWhere('upid', $this->openTask) : null)
                ? self::taskName($open['type']).' on '.($open['vmid'] ? ($names[$open['vmid']] ?? "ID {$open['vmid']}") : $open['node']).', '.$open['started']?->timezone(config('app.display_timezone'))->format('M j, g:i A')
                : 'Log',
            'zone' => config('app.display_timezone'),
        ]);
    }

    /**
     * Whether it is fine, and why not. Rank 0 is a problem, 1 is stopped on purpose, 2 is running.
     *
     * @param  Collection<int, array<string, mixed>>  $tasks
     * @return array{rank: int, state: string, color: string, why: ?string}
     */
    private function health(array $guest, Collection $tasks): array
    {
        $last = $tasks->first(fn (array $task) => $task['vmid'] === $guest['vmid'] && $task['ended']);
        $lastFailed = $last && $this->hasFailed($last) ? (self::TASK_NAMES[$last['type']] ?? $last['type']).' failed: '.$last['status'] : null;

        return match (true) {
            $guest['node_offline'] => ['rank' => 0, 'state' => 'Server offline', 'color' => 'danger', 'why' => "{$guest['node']} is not answering"],
            $guest['status'] === 'unknown' => ['rank' => 0, 'state' => 'Unknown', 'color' => 'danger', 'why' => 'Proxmox cannot tell its state'],
            in_array($guest['ha'], ['error', 'fence'], true) => ['rank' => 0, 'state' => 'Error', 'color' => 'danger', 'why' => "High availability says {$guest['ha']}"],
            $guest['status'] !== 'running' && $guest['ha'] === 'started' => ['rank' => 0, 'state' => 'Should be running', 'color' => 'danger', 'why' => 'High availability wants it started'],
            $lastFailed !== null => ['rank' => 0, 'state' => $guest['status'] === 'running' ? 'Running, task failed' : 'Task failed', 'color' => 'danger', 'why' => $lastFailed],
            $guest['status'] === 'running' => ['rank' => 2, 'state' => 'Running', 'color' => 'success', 'why' => null],
            $guest['status'] === 'paused' => ['rank' => 1, 'state' => 'Paused', 'color' => 'warning', 'why' => null],
            default => ['rank' => 1, 'state' => ucfirst($guest['status']), 'color' => 'gray', 'why' => null],
        };
    }

    /** @param  array{status: ?string, ended: mixed}  $task */
    private function hasFailed(array $task): bool
    {
        return $task['ended'] !== null && $task['status'] !== null && $task['status'] !== 'OK' && ! str_starts_with($task['status'], 'WARNINGS');
    }

    /** @return array{guests?: list<array<string, mixed>>, nodes?: list<array<string, mixed>>, tasks?: list<array<string, mixed>>, error?: string, at?: int} */
    private function read(): array
    {
        return Cache::remember($this->cacheKey(), self::CACHE_SECONDS, function (): array {
            try {
                $client = $this->client();

                // The cache keeps only plain values, so times are stored as numbers.
                $tasks = collect(rescue(fn () => $client->tasks(), [], false))
                    ->map(fn (array $task) => [...$task, 'started' => $task['started']?->timestamp, 'ended' => $task['ended']?->timestamp])->all();

                return [...$client->overview(), 'tasks' => $tasks, 'at' => now()->timestamp];
            } catch (ToolException $e) {
                return ['error' => $e->getMessage(), 'at' => now()->timestamp];
            } catch (Throwable $e) {
                // Whatever went wrong, the rest of the company's page still shows.
                report($e);

                return ['error' => 'Proxmox sent an answer we could not read.', 'at' => now()->timestamp];
            }
        });
    }

    private function client(): ProxmoxClient
    {
        $connection = ToolConnection::where(['telco_id' => $this->telcoId, 'kind' => ToolConnection::PROXMOX, 'is_enabled' => true])->first()
            ?? throw new ToolException('Proxmox is not connected for this company.');

        return new ProxmoxClient($connection);
    }

    private function cacheKey(): string
    {
        return "proxmox:overview:{$this->telcoId}";
    }
}
