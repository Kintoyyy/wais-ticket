<div style="display:grid;gap:.5rem;font-size:.875rem">
    @forelse ($getRecord()->tickets()->with('telco')->get() as $t)
        <div style="overflow-wrap:anywhere"><a href="{{ \App\Filament\Admin\Resources\TicketResource::getUrl('view', ['record' => $t]) }}" style="font-weight:600;text-decoration:underline">{{ $t->number }}</a> {{ $t->telco->name }} · {{ $t->subject }} <span style="opacity:.7">{{ $t->status->getLabel() }}</span></div>
    @empty
        <div style="opacity:.7">No tickets yet.</div>
    @endforelse
</div>
