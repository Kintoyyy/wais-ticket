<x-filament-panels::page>
    <x-filament::section>
        @if ($briefing)
            <div style="font-size:.8125rem;opacity:.7;margin-bottom:.75rem">
                {{ $briefing['facts']['today'] }} · written {{ \Illuminate\Support\Carbon::parse($briefing['written_at'])->diffForHumans() }}
            </div>
            <div style="font-size:.9375rem;max-width:56rem">
                @include('briefing.body', ['briefing' => $briefing])
            </div>
        @else
            <div style="display:grid;gap:.5rem;justify-items:start">
                <div style="font-weight:600">Not written yet today</div>
                <div style="opacity:.75;font-size:.875rem">
                    Use "Write it now" to see what is waiting for you.{{ $aiOn ? ' The AI takes up to a minute.' : ' AI help is off, so it lists the facts without a written summary.' }}
                </div>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
