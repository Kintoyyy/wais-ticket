@if ($status)
    @php($tz = config('app.display_timezone'))
    @php($what = $status['kind'] === 'restore' ? 'Restoring '.$status['name'] : 'Backing up')
    <div @if ($busy) wire:poll.5s @endif
        style="display:flex;align-items:flex-start;gap:.75rem;padding:.875rem 1rem;border-radius:.75rem;border:1px solid color-mix(in oklab, currentColor 14%, transparent);font-size:.875rem">
        @if ($busy)
            <x-filament::loading-indicator style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:.125rem" />
            <div>
                <strong>{{ $what }}…</strong>
                <div style="opacity:.7">{{ $status['state'] === 'waiting' ? 'Starts within a minute.' : 'Started '.$status['at']->diffForHumans().'.' }} {{ $status['by_name'] ? 'Asked for by '.$status['by_name'].'.' : '' }}</div>
            </div>
        @elseif ($status['state'] === 'failed')
            <x-filament::icon icon="heroicon-o-x-circle" style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:.125rem;color:var(--danger-500)" />
            <div>
                <strong>{{ $status['kind'] === 'restore' ? 'The restore failed' : 'The backup failed' }}</strong>, {{ $status['at']->timezone($tz)->format('M j, g:i A') }}
                <div style="opacity:.8">{{ $status['message'] }} Nothing was changed.</div>
            </div>
        @else
            <x-filament::icon icon="heroicon-o-check-circle" style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:.125rem;color:var(--success-500)" />
            <div>
                <strong>{{ $status['kind'] === 'restore' ? 'Restore finished' : 'Backup finished' }}</strong>, {{ $status['at']->timezone($tz)->format('M j, g:i A') }}
                <div style="opacity:.8">{{ $status['message'] }}</div>
            </div>
        @endif
    </div>
@endif
