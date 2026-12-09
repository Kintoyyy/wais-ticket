<div style="display:grid;gap:1rem;font-size:.875rem">
    <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:end">
        <label style="flex:2 1 12rem">
            <span style="opacity:.7">Search</span>
            <x-filament::input.wrapper><x-filament::input type="search" wire:model.live.debounce.400ms="search" placeholder="{{ $assetId ? 'Problem, fix or ticket number' : 'Problem, fix, device or ticket number' }}" /></x-filament::input.wrapper>
        </label>
        <label style="flex:1 1 9rem">
            <span style="opacity:.7">Show</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="kind">
                    <option value="">Everything</option>
                    @foreach ($kinds as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label style="flex:1 1 9rem"><span style="opacity:.7">From</span><x-filament::input.wrapper><x-filament::input type="date" wire:model.live="from" /></x-filament::input.wrapper></label>
        <label style="flex:1 1 9rem"><span style="opacity:.7">To</span><x-filament::input.wrapper><x-filament::input type="date" wire:model.live="until" /></x-filament::input.wrapper></label>
        @if ($filtered)<x-filament::button color="gray" wire:click="clear">Clear</x-filament::button>@endif
    </div>

    <div style="display:grid">
        @forelse ($entries as $e)
            <div wire:key="{{ $e['key'] }}" style="padding:.75rem 0;border-top:1px solid rgb(128 128 128 / .2);display:grid;gap:.2rem;overflow-wrap:anywhere">
                <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center">
                    <x-filament::badge :color="$e['color']">{{ $e['badge'] }}</x-filament::badge>
                    <span style="opacity:.7">{{ $e['at']->timezone(config('app.display_timezone'))->format('M j, Y, g:i A') }}</span>
                </div>
                <div style="font-weight:600">
                    @if ($e['url'])<a href="{{ $e['url'] }}" style="text-decoration:underline">{{ $e['title'] }}</a>@else{{ $e['title'] }}@endif
                </div>
                <div style="opacity:.8">
                    @if ($e['deviceUrl'])<a href="{{ $e['deviceUrl'] }}" style="text-decoration:underline">{{ $e['device']->name }}</a> · @endif{{ $e['facts'] }}@if ($e['ticket']) · <a href="{{ $e['ticketUrl'] }}" style="text-decoration:underline">{{ $e['ticket']->number }}</a>@endif@if ($e['librenmsUrl']) · <a href="{{ $e['librenmsUrl'] }}" target="_blank" rel="noopener noreferrer" style="text-decoration:underline">LibreNMS</a>@endif
                </div>
                @if (filled($e['note']))<div style="white-space:pre-line;padding:.5rem .75rem;border-radius:.5rem;background:rgb(128 128 128 / .1)">{{ $e['note'] }}</div>@endif
            </div>
        @empty
            <div style="padding:1.5rem 0;text-align:center;opacity:.7">{{ $filtered ? 'Nothing matches. Try a different search or dates.' : 'No problems recorded yet.' }}</div>
        @endforelse
    </div>

    @if ($entries->hasPages())<x-filament::pagination :paginator="$entries" />@endif
</div>
