<div style="display:grid;gap:.75rem;font-size:.875rem">
    @foreach ($getRecord()->updates()->with('user')->latest('id')->get() as $u)
        <div style="border-left:3px solid #0d9488;padding-left:.75rem;overflow-wrap:anywhere">
            <div style="opacity:.7">{{ $u->status->getLabel() }} · {{ $u->user?->name ?? 'System' }} · {{ $u->created_at->timezone(config('app.display_timezone'))->format('M j, g:i A') }}</div>
            <div style="white-space:pre-line">{{ $u->body }}</div>
        </div>
    @endforeach
</div>
