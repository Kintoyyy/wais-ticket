<div style="display:grid;gap:.25rem;font-size:.875rem">
    @forelse ($jobs as $job)
        <div style="padding:.5rem 0;border-bottom:1px solid rgb(128 128 128 / .2)">
            <div><strong>{{ $job['what'] }}</strong> <span style="opacity:.6">{{ $job['when'] }}</span></div>
            <div style="opacity:.8;overflow-wrap:anywhere">{{ $job['why'] }}</div>
        </div>
    @empty
        <div style="opacity:.7">Nothing failed.</div>
    @endforelse
</div>
