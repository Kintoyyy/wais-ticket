<x-filament-panels::page>
    <style>
        .wt-up { display: grid; gap: .75rem; font-size: .875rem; overflow-wrap: anywhere; }
        .wt-up-version { display: flex; gap: .75rem; align-items: baseline; flex-wrap: wrap; }
        .wt-up-version strong { font-size: 1.5rem; font-family: ui-monospace, monospace; }
        .wt-up-muted { opacity: .7; }
        .wt-up-list { display: grid; gap: .5rem; margin: 0; padding: 0; list-style: none; }
        .wt-up-list li { display: flex; flex-wrap: wrap; gap: .25rem .75rem; align-items: baseline; padding: .5rem 0; border-bottom: 1px solid rgb(128 128 128 / .2); }
        .wt-up-list code, .wt-up-command { font-family: ui-monospace, monospace; }
        .wt-up-command { display: block; padding: .5rem .75rem; border-radius: .5rem; background: rgb(128 128 128 / .12); user-select: all; }
    </style>

    {{-- Plain fetches first, so the page doesn't show an error while the server restarts. --}}
    <div class="wt-up"
        @if ($isUpdating || $isChecking)
            x-data x-init="setInterval(async () => { try { if ((await fetch('{{ url('/up') }}', { cache: 'no-store' })).ok) { $wire.$refresh() } } catch {} }, 5000)"
        @endif
    >
        <x-filament::section heading="This version">
            @if ($current)
                <div class="wt-up-version">
                    <strong>{{ $current['short'] }}</strong>
                    <span>{{ $current['title'] }}</span>
                </div>
                @if ($current['date'])
                    <div class="wt-up-muted">Made {{ $current['date']->timezone($zone)->format('M j, Y, g:i A') }}, {{ $current['date']->diffForHumans() }}</div>
                @endif
            @else
                <span class="wt-up-muted">Unknown. It shows after the next update with deploy.sh.</span>
            @endif
        </x-filament::section>

        <x-filament::section heading="Updates">
            <div class="wt-up">
                @if ($isUpdating)
                    <div style="display:flex;gap:.5rem;align-items:center">
                        <x-filament::loading-indicator class="h-5 w-5" />
                        <strong>Installing the newest version.</strong>
                    </div>
                    <span class="wt-up-muted">It takes a few minutes. The app goes offline for about a minute near the end, and this page comes back by itself.</span>
                @elseif (! $canUpdateHere)
                    <span>This server doesn't look for new versions by itself yet. To update from this page, run this on the server once:</span>
                    <code class="wt-up-command">cd ~/wais-ticket && sudo ./deploy.sh auto-update</code>
                    <span class="wt-up-muted">Until then, update by running <code>sudo ./deploy.sh</code> in the same folder.</span>
                @else
                    @if ($isLate)
                        <x-filament::badge color="warning" style="justify-self:start">The server stopped checking. Run sudo ./deploy.sh auto-update again.</x-filament::badge>
                    @endif

                    @if ($available)
                        <strong>{{ count($available) === 1 ? '1 newer version' : count($available).' newer versions' }} on GitHub</strong>
                        <ul class="wt-up-list">
                            @foreach ($available as $version)
                                <li>
                                    <code>{{ $version['short'] }}</code>
                                    <span style="flex:1 1 12rem">{{ $version['title'] }}</span>
                                    @if ($version['date'])
                                        <span class="wt-up-muted" title="{{ $version['date']->timezone($zone)->format('M j, Y, g:i A') }}">{{ $version['date']->diffForHumans() }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <x-filament::icon icon="heroicon-m-check-circle" class="h-5 w-5" style="color:var(--success-600)" />
                            <strong>Up to date</strong>
                        </div>
                    @endif

                    <span class="wt-up-muted">
                        {{ $isChecking ? 'Looking on GitHub now…' : 'Checked '.($checkedAt?->diffForHumans() ?? 'never').'. The server looks every hour.' }}
                    </span>
                @endif

                @if ($last && ! $isUpdating)
                    <span @class(['wt-up-muted' => $last['worked']]) @style(['color:var(--danger-600)' => ! $last['worked']])>
                        {{ $last['worked']
                            ? 'Last updated '.$last['at']->diffForHumans().'.'
                            : 'The last update failed '.$last['at']->diffForHumans().'. Run sudo ./deploy.sh on the server to see why.' }}
                    </span>
                @endif
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
