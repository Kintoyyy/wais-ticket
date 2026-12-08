<div style="display:grid;gap:1rem;font-size:.875rem;overflow-wrap:anywhere">
    @foreach ($getRecord()->changeRequests()->latest('id')->get() as $c)
        <div style="display:grid;gap:.375rem">
            <div><strong>{{ $c->title }}</strong> <x-filament::badge :color="$c->status->getColor()" style="display:inline-flex">{{ $c->status->getLabel() }}</x-filament::badge></div>
            <div><span style="opacity:.7">Risk:</span> {{ ucfirst($c->risk) }}
                @if ($c->starts_at) · <span style="opacity:.7">When:</span> {{ $c->starts_at->timezone(config('app.display_timezone'))->format('M j, g:i A') }}@if ($c->ends_at) to {{ $c->ends_at->timezone(config('app.display_timezone'))->format('M j, g:i A') }}@endif @endif
            </div>
            <div><div style="opacity:.7">What we'll do</div><div style="white-space:pre-line">{{ $c->plan }}</div></div>
            <div><div style="opacity:.7">If it goes wrong</div><div style="white-space:pre-line">{{ $c->rollback_plan }}</div></div>
            @if ($c->decided_at)
                <div style="opacity:.8">{{ $c->decided_by_name }}, {{ $c->decided_at->timezone(config('app.display_timezone'))->format('M j, g:i A') }}@if (filled($c->decision_note)): {{ $c->decision_note }}@endif</div>
            @endif
        </div>
    @endforeach
</div>
