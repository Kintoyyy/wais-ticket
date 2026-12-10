<div class="wt-px">
    <style>
        .wt-px { display: grid; gap: 1rem; font-size: .875rem; }
        .wt-px-top { display: flex; gap: .5rem 1rem; align-items: center; flex-wrap: wrap; }
        .wt-px-muted { opacity: .7; }
        .wt-px-table { width: 100%; border-collapse: collapse; }
        .wt-px-table th { text-align: left; font-weight: 500; opacity: .7; padding: .375rem .5rem; border-bottom: 1px solid rgb(128 128 128 / .25); white-space: nowrap; }
        .wt-px-table td { padding: .375rem .5rem; border-bottom: 1px solid rgb(128 128 128 / .15); vertical-align: top; }
        .wt-px-table tr.wt-px-picked td { background: rgb(128 128 128 / .1); }
        .wt-px-scroll { overflow-x: auto; max-height: 28rem; overflow-y: auto; }
        .wt-px-link { text-decoration: underline; text-underline-offset: 2px; cursor: pointer; text-align: left; }
        .wt-px-num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .wt-px-bad { color: var(--danger-600); }
        .dark .wt-px-bad { color: var(--danger-400); }
        .wt-px-log { margin: 0; max-height: 60vh; overflow: auto; padding: .75rem; border-radius: .5rem; background: rgb(128 128 128 / .12); font: .75rem/1.5 ui-monospace, monospace; white-space: pre-wrap; overflow-wrap: anywhere; }
    </style>

    @if ($error)
        <div class="wt-px-top">
            <x-filament::badge color="danger">Not reachable</x-filament::badge>
            <span>{{ $error }}</span>
            <x-filament::button size="xs" color="gray" wire:click="refresh">Try again</x-filament::button>
        </div>
    @else
        <div class="wt-px-top">
            @if ($counts['problem'])
                <x-filament::badge color="danger" icon="heroicon-m-exclamation-triangle">{{ $counts['problem'] }} with a problem</x-filament::badge>
            @endif
            <x-filament::badge color="success">{{ $counts['running'] }} running</x-filament::badge>
            @if ($counts['stopped'])
                <x-filament::badge color="gray">{{ $counts['stopped'] }} stopped</x-filament::badge>
            @endif
            <span class="wt-px-muted">
                Servers:
                @foreach ($nodes as $node)
                    <span @class(['wt-px-bad' => ! $node['online']])>{{ $node['name'] }}{{ $node['online'] ? '' : ' (offline)' }}</span>@if (! $loop->last), @endif
                @endforeach
            </span>
            <span class="wt-px-muted" style="margin-left:auto">Checked {{ $checkedAt?->diffForHumans() }}</span>
            <x-filament::button size="xs" color="gray" icon="heroicon-m-arrow-path" wire:click="refresh">Refresh</x-filament::button>
        </div>

        @if ($guests->isEmpty())
            <div>
                <p style="font-weight:500">No VMs or containers came back.</p>
                <p class="wt-px-muted">Proxmox only lists what the API token may see, so this token most likely can't see any. A token with "Privilege Separation" ticked doesn't get its user's permissions. To give it read-only access, run this on one Proxmox server, then press Refresh:</p>
                <pre class="wt-px-log" style="margin-top:.5rem;user-select:all">pveum acl modify / --tokens '{{ $tokenId ?: 'user@realm!tokenname' }}' --roles PVEAuditor</pre>
            </div>
        @else
            <div class="wt-px-scroll">
                <table class="wt-px-table">
                    <thead><tr><th>Name</th><th>ID</th><th>Status</th><th>CPU</th><th>Memory</th><th>Up for</th><th>Server</th></tr></thead>
                    <tbody>
                        @foreach ($guests as $guest)
                            <tr wire:key="g-{{ $guest['vmid'] }}" @class(['wt-px-picked' => $vmid === $guest['vmid']])>
                                <td>
                                    <button type="button" class="wt-px-link" wire:click="showTasksFor({{ $guest['vmid'] }})" title="Show its tasks">{{ $guest['name'] }}</button>
                                    <span class="wt-px-muted">{{ $guest['kind'] }}</span>
                                    @if ($guest['why'])
                                        <div class="wt-px-bad" style="font-size:.75rem">{{ $guest['why'] }}</div>
                                    @endif
                                </td>
                                <td class="wt-px-num">{{ $guest['vmid'] }}</td>
                                <td>
                                    <x-filament::badge size="sm" :color="$guest['color']">{{ $guest['state'] }}</x-filament::badge>
                                    @if ($guest['lock'])
                                        <x-filament::badge size="sm" color="warning">Locked: {{ $guest['lock'] }}</x-filament::badge>
                                    @endif
                                </td>
                                <td class="wt-px-num">{{ $guest['status'] === 'running' && $guest['cpu'] !== null ? $guest['cpu'].'%' : '–' }}</td>
                                <td class="wt-px-num">{{ $guest['status'] === 'running' && $guest['memory'] !== null ? $guest['memory'].'%' : '–' }}</td>
                                <td class="wt-px-num">{{ $guest['uptime'] ? \Carbon\CarbonInterval::seconds($guest['uptime'])->cascade()->forHumans(['short' => true, 'parts' => 2]) : '–' }}</td>
                                <td>{{ $guest['node'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div style="display:grid;gap:.5rem">
            <div class="wt-px-top">
                <strong>{{ $filteredName ? "Tasks for {$filteredName}" : 'Newest tasks' }}</strong>
                @if ($filteredName)
                    <x-filament::link tag="button" size="sm" wire:click="showTasksFor(null)">Show all</x-filament::link>
                @endif
            </div>
            @if ($tasks->isEmpty())
                <span class="wt-px-muted">None recently.</span>
            @else
                <div class="wt-px-scroll" style="max-height:20rem">
                    <table class="wt-px-table">
                        <thead><tr><th>When</th><th>What</th><th>On</th><th>By</th><th>Result</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($tasks as $task)
                                <tr wire:key="t-{{ md5($task['upid']) }}">
                                    <td class="wt-px-num" title="{{ $task['started']?->timezone($zone)->format('M j, Y, g:i:s A') }}">{{ $task['started']?->timezone($zone)->format('M j, g:i A') }}</td>
                                    <td>{{ $task['what'] }}</td>
                                    <td>{{ $task['guest'] ?? $task['node'] }}</td>
                                    <td class="wt-px-muted">{{ $task['user'] }}</td>
                                    <td>
                                        @if (! $task['ended'])
                                            <x-filament::badge size="sm" color="info">Running</x-filament::badge>
                                        @elseif ($task['failed'])
                                            <span class="wt-px-bad">{{ \Illuminate\Support\Str::limit($task['status'], 80) }}</span>
                                        @else
                                            <span class="wt-px-muted">{{ str_starts_with((string) $task['status'], 'WARNINGS') ? 'Done, with warnings' : 'Done' }}</span>
                                        @endif
                                    </td>
                                    <td><x-filament::link tag="button" size="sm" wire:click="showLog({{ \Illuminate\Support\Js::from($task['upid']) }})">Log</x-filament::link></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    <x-filament::modal id="proxmox-log-{{ $this->getId() }}" width="4xl" :heading="$logTitle">
        <pre class="wt-px-log">{{ $log ? implode("\n", $log) : 'This task wrote nothing.' }}</pre>
    </x-filament::modal>
</div>
