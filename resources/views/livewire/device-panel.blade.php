<div style="font-size:.875rem;display:grid;gap:.35rem;overflow-wrap:anywhere">
    @if ($asset)
        <div><a href="{{ \App\Filament\Admin\Resources\AssetResource::getUrl('view', ['record' => $asset]) }}" style="font-weight:600;text-decoration:underline">{{ $asset->name }}</a>
            @if ($asset->is_up !== null)
                <x-filament::badge :color="$asset->is_up ? 'success' : 'danger'" style="display:inline-flex">{{ $asset->is_up ? 'Up' : 'Down' }} at last sync</x-filament::badge>
            @endif
        </div>
        @foreach (['Description' => $asset->description, 'System name' => $asset->sys_name !== $asset->name ? $asset->sys_name : null, 'Hostname' => ! in_array($asset->hostname, [$asset->ip, $asset->name], true) ? $asset->hostname : null, 'IP' => $asset->ip, 'Model' => $asset->hardware, 'Version' => trim($asset->os.' '.$asset->version), 'Site' => $asset->site?->name, 'Notes' => $asset->notes] as $label => $value)
            @if (filled($value))<div><span style="opacity:.7">{{ $label }}:</span> {{ $value }}</div>@endif
        @endforeach
        @if ($live)
            @foreach ($live['availability'] as $a)
                @if (isset($a['duration'], $a['availability_perc']))
                    <div><span style="opacity:.7">Uptime, last {{ \Carbon\CarbonInterval::seconds((int) $a['duration'])->cascade()->forHumans(['parts' => 1]) }}:</span> {{ round((float) $a['availability_perc'], 2) }}%</div>
                @endif
            @endforeach
            @foreach ($live['outages'] as $o)
                <div><span style="opacity:.7">Outage:</span> {{ \Illuminate\Support\Carbon::createFromTimestamp((int) ($o['going_down'] ?? 0), $timezone)->format('M j, g:i A') }}
                    {{ empty($o['up_again']) ? '(still down)' : 'to '.\Illuminate\Support\Carbon::createFromTimestamp((int) $o['up_again'], $timezone)->format('M j, g:i A') }}</div>
            @endforeach
        @elseif ($asset->connection)
            <div style="opacity:.7">Live details aren't available from LibreNMS right now.</div>
        @endif
        @if ($url = $asset->librenmsUrl())
            <div style="margin-top:.35rem"><x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-arrow-top-right-on-square" :href="$url" target="_blank" rel="noopener noreferrer">Open in LibreNMS</x-filament::button></div>
        @endif
    @endif
</div>
