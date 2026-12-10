@php($telco = ($record = $getRecord()) instanceof \App\Models\Telco ? $record : $record->telco)
@php($line = 'display:flex;align-items:center;gap:.5rem;min-width:0')
@php($icon = 'width:1rem;height:1rem;flex-shrink:0;opacity:.6')
@php($link = 'color:var(--primary-500);overflow-wrap:anywhere')
<div style="display:grid;gap:.75rem;font-size:.875rem">
    @forelse ($telco->contacts()->orderBy('escalation_level')->orderBy('name')->get() as $c)
        <div style="border:1px solid color-mix(in oklab, currentColor 14%, transparent);border-radius:.75rem;padding:.875rem 1rem;display:grid;gap:.5rem">
            <div style="display:flex;align-items:flex-start;gap:.625rem">
                <x-filament::badge color="gray" style="flex-shrink:0">L{{ $c->escalation_level }}</x-filament::badge>
                <div style="min-width:0">
                    <div style="font-weight:600;line-height:1.3">{{ $c->name }}</div>
                    @if ($c->position)
                        <div style="opacity:.65;font-size:.8125rem">{{ $c->position }}</div>
                    @endif
                </div>
            </div>

            @if ($c->phone || $c->email || $c->messenger)
                <div style="display:grid;gap:.375rem">
                    @if ($c->phone)
                        <div style="{{ $line }}">
                            <x-filament::icon icon="heroicon-m-phone" style="{{ $icon }}" />
                            <a href="tel:{{ preg_replace('/[^+\d]/', '', $c->phone) }}" style="{{ $link }}">{{ $c->phone }}</a>
                        </div>
                    @endif
                    @if ($c->email)
                        <div style="{{ $line }}">
                            <x-filament::icon icon="heroicon-m-envelope" style="{{ $icon }}" />
                            <a href="mailto:{{ $c->email }}" style="{{ $link }}">{{ $c->email }}</a>
                        </div>
                    @endif
                    @if ($c->messenger && preg_match(\App\Filament\Support\ContactFields::MESSENGER, $c->messenger))
                        <div style="{{ $line }}">
                            <x-filament::icon icon="heroicon-m-chat-bubble-oval-left-ellipsis" style="{{ $icon }}" />
                            <a href="{{ $c->messenger }}" target="_blank" rel="noopener noreferrer" style="{{ $link }}">Messenger</a>
                        </div>
                    @endif
                </div>
            @endif

            @if ($when = collect([$c->preferred_channel ? "Prefers {$c->preferred_channel}" : null, $c->available_hours])->filter()->implode(' · '))
                <div style="{{ $line }};opacity:.7;font-size:.8125rem;padding-top:.5rem;border-top:1px solid color-mix(in oklab, currentColor 10%, transparent)">
                    <x-filament::icon icon="heroicon-m-clock" style="{{ $icon }}" />
                    <span>{{ $when }}</span>
                </div>
            @endif
            @if ($c->instructions)
                <div style="display:flex;align-items:flex-start;gap:.5rem;opacity:.7;font-size:.8125rem">
                    <x-filament::icon icon="heroicon-m-information-circle" style="{{ $icon }};margin-top:.125rem" />
                    <span>{{ $c->instructions }}</span>
                </div>
            @endif
        </div>
    @empty
        <div style="opacity:.7">No contacts yet. Add them on the company's profile.</div>
    @endforelse
</div>
