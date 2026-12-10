@php($telco = ($record = $getRecord()) instanceof \App\Models\Telco ? $record : $record->telco)
<div style="display:grid;gap:.75rem;font-size:.875rem">
    @forelse ($telco->contacts()->orderBy('escalation_level')->orderBy('name')->get() as $c)
        <div>
            <div><strong>L{{ $c->escalation_level }} · {{ $c->name }}</strong>@if ($c->position) <span style="opacity:.7">{{ $c->position }}</span>@endif</div>
            <div>
                @if ($c->phone)<a href="tel:{{ preg_replace('/[^+\d]/', '', $c->phone) }}" style="text-decoration:underline">{{ $c->phone }}</a>@endif
                @if ($c->email)<a href="mailto:{{ $c->email }}" style="text-decoration:underline">{{ $c->email }}</a>@endif
                @if ($c->messenger && preg_match(\App\Filament\Support\ContactFields::MESSENGER, $c->messenger))<a href="{{ $c->messenger }}" target="_blank" rel="noopener noreferrer" style="text-decoration:underline">Messenger</a>@endif
            </div>
            <div style="opacity:.7">{{ collect([$c->preferred_channel ? "Prefers {$c->preferred_channel}" : null, $c->available_hours, $c->instructions])->filter()->implode(' · ') }}</div>
        </div>
    @empty
        <div style="opacity:.7">No contacts yet. Add them on the company's profile.</div>
    @endforelse
</div>
