<div style="display:grid;gap:1.5rem">
    <style>
        .dm-tools { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: space-between; margin-bottom: 1rem; }
        .dm-graphs { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 24rem), 1fr)); gap: 1rem; }
        .dm-graph { display: grid; gap: .375rem; min-width: 0; font-size: .875rem; font-weight: 500; }
        .dm-graph span:last-child { display: block; min-height: 8rem; padding: .5rem; border-radius: .5rem; background: #fff; border: 1px solid rgb(128 128 128 / .25); }
        .dm-graph img { width: 100%; height: auto; }
        .dm-logs { font-size: .8125rem; max-height: 26rem; overflow-y: auto; scrollbar-width: thin; }
        .dm-logs > div { display: grid; grid-template-columns: 10.5rem 1fr; gap: .125rem 1rem; padding: .5rem 0; border-top: 1px solid rgb(128 128 128 / .2); overflow-wrap: anywhere; }
        .dm-logs time { opacity: .7; font-variant-numeric: tabular-nums; }
        .dm-logs .fi-badge { display: inline-flex; margin-right: .25rem; }
        @media (max-width: 639px) { .dm-logs > div { grid-template-columns: 1fr; } }
    </style>

    @if ($faults->isNotEmpty())
        <x-filament::section heading="What is wrong now">
            <div class="dm-logs">
                @foreach ($faults as $fault)
                    <div wire:key="f{{ $fault->id }}">
                        <time>{{ $fault->raised_at->diffForHumans() }}</time>
                        <span>
                            <x-filament::badge size="sm" :color="$fault->severity === 'critical' ? 'danger' : 'warning'">{{ ucfirst($fault->severity) }}</x-filament::badge>
                            {{ $fault->rule_name }}@if ($fault->fault): {{ $fault->fault }}@endif
                            @if ($fault->ticket) · <x-filament::link :href="\App\Filament\Admin\Resources\TicketResource::getUrl('view', ['record' => $fault->ticket], panel: 'admin')">{{ $fault->ticket->number }}</x-filament::link>@endif
                        </span>
                    </div>
                @endforeach
            </div>
            <x-filament::link :href="$asset->librenmsUrl('alerts')" target="_blank" rel="noopener noreferrer" size="sm">See them in LibreNMS</x-filament::link>
        </x-filament::section>
    @endif

    <x-filament::section heading="Graphs">
        @if ($graphs['error'])
            <p style="font-size:.875rem">{{ $graphs['error'] }}</p>
        @else
            <div class="dm-tools">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="days" aria-label="How far back">
                        @foreach ($ranges as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-arrow-top-right-on-square" :href="$asset->librenmsUrl('graphs')" target="_blank" rel="noopener noreferrer">More in LibreNMS</x-filament::button>
            </div>
            <div class="dm-graphs">
                @foreach ($graphs['items'] as $type => $label)
                    @php($url = route('devices.graph', ['asset' => $asset, 'type' => $type, 'days' => $range]))
                    <a class="dm-graph" wire:key="{{ $type }}-{{ $range }}" href="{{ $url }}&amp;large=1" target="_blank" rel="noopener" data-preview="image" data-name="{{ $asset->name }}: {{ $label }}, {{ strtolower($ranges[$range]) }}" x-data x-init="$nextTick(() => { const img = $el.querySelector('img'); if (img.complete && ! img.naturalWidth) $el.remove() })">
                        <span>{{ $label }}</span>
                        <span><img src="{{ $url }}" alt="{{ $label }}, {{ strtolower($ranges[$range]) }}" width="600" height="200" x-on:error="$el.closest('a').remove()"></span>
                    </a>
                @endforeach
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Logs">
        <div class="dm-tools">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="log" aria-label="Which log">
                    @foreach ($kinds as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-arrow-top-right-on-square" :href="$asset->librenmsUrl('logs')" target="_blank" rel="noopener noreferrer">All logs in LibreNMS</x-filament::button>
        </div>
        @if ($logs['error'])
            <p style="font-size:.875rem">{{ $logs['error'] }}</p>
        @else
            <div class="dm-logs" tabindex="0" role="region" aria-label="Log">
                @forelse ($logs['items'] as $line)
                    <div>
                        <time>{{ $line['at'] }}</time>
                        <span>@if ($line['level'])<x-filament::badge size="sm" :color="$line['level'] === 'Error' ? 'danger' : 'warning'">{{ $line['level'] }}</x-filament::badge>@endif @if ($line['source'])<strong>{{ $line['source'] }}</strong> @endif{{ $line['message'] }}</span>
                    </div>
                @empty
                    <p style="opacity:.7">Nothing in this log.</p>
                @endforelse
            </div>
            @if ($hasMore)
                <div style="margin-top:.75rem"><x-filament::button size="sm" color="gray" wire:click="more">Show more</x-filament::button></div>
            @endif
            @if ($logs['items'])
                <p style="font-size:.75rem;opacity:.7;margin-top:.75rem">Times are the ones on the company's LibreNMS server.</p>
            @endif
        @endif
    </x-filament::section>
</div>
