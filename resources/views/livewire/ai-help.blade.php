<div class="ai-help" @if ($isPending) wire:poll.3s @endif>
    <style>
        .ai-help { display: grid; gap: .625rem; font-size: .875rem; line-height: 1.5; overflow-wrap: anywhere; }
        .ai-help ul { list-style: disc; padding-left: 1.125rem; display: grid; gap: .25rem; }
        .ai-help a { text-decoration: underline; }
        .ai-foot { font-size: .75rem; opacity: .7; }
    </style>
    @php($r = $answer?->result)
    @php($labels = ['ok' => ['Looks fine', 'success'], 'watch' => ['Keep an eye on it', 'warning'], 'problem' => ['Has a problem', 'danger']])

    @if ($r && isset($r['status']))
        <div><x-filament::badge :color="$labels[$r['status']][1] ?? 'gray'" style="width:fit-content">{{ $labels[$r['status']][0] ?? $r['status'] }}</x-filament::badge></div>
    @endif
    @if ($r)
        <div>{{ $r['summary'] ?? $r['headline'] ?? '' }}</div>
    @endif
    @if (! empty($r['findings']))
        <ul>@foreach ($r['findings'] as $line)<li>{{ $line }}</li>@endforeach</ul>
    @endif
    @foreach ($r['devices'] ?? [] as $device)
        @if ($asset = $devices[$device['id']] ?? null)
            <div>
                <span style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
                    <a href="{{ \App\Filament\Admin\Resources\AssetResource::getUrl('view', ['record' => $asset]) }}">{{ $asset->name }}</a>
                    <x-filament::badge size="sm" :color="$labels[$device['status']][1] ?? 'gray'">{{ $labels[$device['status']][0] ?? '' }}</x-filament::badge>
                </span>
                {{ $device['reason'] }} <strong>{{ $device['next_step'] }}</strong>
            </div>
        @endif
    @endforeach
    @if (! empty($r['next_steps']))
        <div>
            <strong>Next steps</strong>
            <ul>@foreach ($r['next_steps'] as $line)<li>{{ $line }}</li>@endforeach</ul>
        </div>
    @endif
    @if ($answer)
        <div class="ai-foot">Written by AI {{ $answer->created_at->diffForHumans() }}. Check before acting.@if ($isOutdated) <strong>There is newer activity.</strong>@endif</div>
    @endif
    @if ($error)
        <div role="alert" style="color:#dc2626">{{ $error }}</div>
    @endif
    <div>
        <x-filament::button size="sm" color="gray" icon="heroicon-m-sparkles" wire:click="start" :disabled="$isPending">
            @if ($isPending)
                Working on it…
            @elseif ($subject instanceof \App\Models\Ticket)
                {{ $answer ? 'Summarize again' : 'Summarize this ticket' }}
            @elseif ($subject instanceof \App\Models\Asset)
                {{ $answer ? 'Check again' : 'Check this device' }}
            @else
                {{ $answer ? 'Check again' : 'Check all devices' }}
            @endif
        </x-filament::button>
    </div>
</div>
