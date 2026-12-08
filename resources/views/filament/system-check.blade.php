<x-filament-panels::page>
    <x-filament::section>
        @foreach ($checks as [$name, $ok, $detail])
            <div style="display:flex;gap:1rem;justify-content:space-between;align-items:start;padding:.625rem 0;border-bottom:1px solid rgb(128 128 128 / .2)">
                <div style="overflow-wrap:anywhere"><strong>{{ $name }}</strong><div style="font-size:.875rem;opacity:.75">{{ $detail }}</div></div>
                <x-filament::badge :color="$ok ? 'success' : 'warning'">{{ $ok ? 'Good' : 'Check' }}</x-filament::badge>
            </div>
        @endforeach
    </x-filament::section>
</x-filament-panels::page>
