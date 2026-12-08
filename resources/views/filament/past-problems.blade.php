@php($ticket = $getRecord())
@php($past = \App\Models\Ticket::where('asset_id', $ticket->asset_id)->whereKeyNot($ticket->id)->whereNull('merged_into_id')->with('outage')->latest()->latest('id')->limit(5)->get())
<div style="display:grid;gap:.75rem;font-size:.875rem;overflow-wrap:anywhere">
    @forelse ($past as $t)
        <div>
            <a href="{{ \App\Filament\Admin\Resources\TicketResource::getUrl('view', ['record' => $t]) }}" style="text-decoration:underline;font-weight:600">{{ $t->subject }}</a>
            <div style="opacity:.7">{{ $t->created_at->timezone(config('app.display_timezone'))->format('M j, Y') }} · {{ $t->status->isActive() ? 'Still open' : ($t->close_reason?->getLabel() ?? $t->status->getLabel()) }}</div>
            @if ($fix = $t->resolution ?? $t->outage?->root_cause)<div style="white-space:pre-line">{{ $fix }}</div>@endif
        </div>
    @empty
        <div style="opacity:.7">No other tickets for this device.</div>
    @endforelse
    <a href="{{ \App\Filament\Admin\Resources\AssetResource::getUrl('view', ['record' => $ticket->asset_id]) }}" style="text-decoration:underline">Full device history</a>
</div>
