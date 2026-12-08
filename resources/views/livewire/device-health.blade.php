<div style="font-size:.875rem;display:grid;gap:.35rem;overflow-wrap:anywhere">
    @isset($vm['error'])
        <div style="opacity:.7">{{ $vm['error'] }}</div>
    @endisset
    @isset($vm['running'])
        <div><span style="opacity:.7">VM:</span> <strong style="color:{{ $vm['running'] ? '#16a34a' : '#dc2626' }}">{{ $vm['running'] ? 'Running' : 'Stopped' }}</strong></div>
        <div><span style="opacity:.7">Newest backup:</span>
            @if ($vm['backup'])
                @php($at = \Illuminate\Support\Carbon::createFromTimestamp($vm['backup'], config('app.display_timezone')))
                <strong @if ($at->lt(now()->subDays(2))) style="color:#dc2626" @endif>{{ $at->format('M j, g:i A') }} ({{ $at->diffForHumans() }})</strong>
            @else
                <strong style="color:#dc2626">None found</strong>
            @endif
        </div>
    @endisset
    @foreach ([...array_filter(['CPU' => $vm['cpu'] ?? null, 'Memory' => $vm['memory'] ?? null, 'Disk' => $vm['disk'] ?? null], fn ($v) => $v !== null), ...collect($usage)->pluck('percent', 'name')->all()] as $name => $percent)
        @php($color = $percent >= 90 ? '#dc2626' : ($percent >= 75 ? '#d97706' : '#16a34a'))
        <div>
            <div style="display:flex;justify-content:space-between;gap:.5rem"><span>{{ $name }}</span><strong>{{ round($percent) }}%</strong></div>
            <div style="height:6px;border-radius:3px;background:rgb(128 128 128 / .25)"><div style="height:6px;border-radius:3px;width:{{ max(0, min(100, $percent)) }}%;background:{{ $color }}"></div></div>
        </div>
    @endforeach
</div>
