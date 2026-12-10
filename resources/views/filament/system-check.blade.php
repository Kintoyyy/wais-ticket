<x-filament-panels::page>
    <x-filament::section>
        @foreach ($checks as [$name, $ok, $detail, $fixes])
            <div style="display:flex;gap:1rem;justify-content:space-between;align-items:start;padding:.625rem 0;border-bottom:1px solid rgb(128 128 128 / .2)">
                <div style="overflow-wrap:anywhere;display:grid;gap:.5rem">
                    <div><strong>{{ $name }}</strong><div style="font-size:.875rem;opacity:.75">{{ $detail }}</div></div>
                    @if (! $ok && $fixes)
                        <div style="display:flex;flex-wrap:wrap;gap:.5rem">
                            @foreach ($fixes as $fix)
                                {{ $this->{$fix.'Action'} }}
                            @endforeach
                        </div>
                    @endif
                </div>
                <x-filament::badge :color="$ok ? 'success' : 'warning'" style="flex-shrink:0">{{ $ok ? 'Good' : 'Check' }}</x-filament::badge>
            </div>
        @endforeach
    </x-filament::section>
</x-filament-panels::page>
