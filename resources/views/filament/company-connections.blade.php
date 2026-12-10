<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem">
    @foreach ($this->connections() as $tool)
        <div style="border:1px solid color-mix(in oklab, currentColor 14%, transparent);border-radius:.75rem;padding:1rem;display:flex;flex-direction:column;gap:.5rem">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem">
                <strong>{{ $tool['name'] }}</strong>
                <x-filament::badge :color="$tool['color']" style="flex-shrink:0">{{ $tool['state'] }}</x-filament::badge>
            </div>
            <div style="font-size:.875rem;opacity:.7">{{ $tool['what'] }}</div>
            @if ($tool['address'])
                <a href="{{ $tool['address'] }}" target="_blank" rel="noopener noreferrer" style="font-size:.875rem;word-break:break-all;color:var(--primary-600)">{{ $tool['address'] }}</a>
            @endif
            <div style="margin-top:auto;padding-top:.25rem">{{ $this->{$tool['action'].'Action'} }}</div>
        </div>
    @endforeach
</div>
