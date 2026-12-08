<x-filament-panels::page>
    @if ($unreachable->isNotEmpty() || $maintenance->isNotEmpty())
        <x-filament::section heading="Heads up">
            @foreach ($unreachable as $c)
                <p><strong>{{ $c->telco->name }}</strong> hasn't been monitored since {{ $c->failing_since->timezone($timezone)->format('M j, g:i A') }}. {{ $c->last_error }}</p>
            @endforeach
            @foreach ($maintenance as $w)
                <p><strong>{{ $w->telco->name }}</strong> maintenance: {{ $w->title }}, {{ $w->starts_at->timezone($timezone)->format('M j, g:i A') }} to {{ $w->ends_at->timezone($timezone)->format('M j, g:i A') }}</p>
            @endforeach
        </x-filament::section>
    @endif

    @foreach ($groups as $name => $tickets)
        <x-filament::section :heading="$name.' ('.$tickets->count().')'">
            @forelse ($tickets as $t)
                <div style="padding:.625rem 0;border-bottom:1px solid rgb(128 128 128 / .2);overflow-wrap:anywhere">
                    <a href="{{ \App\Filament\Admin\Resources\TicketResource::getUrl('view', ['record' => $t]) }}" style="font-weight:600;text-decoration:underline">{{ $t->number }}</a>
                    {{ strtoupper($t->severity->value) }} · {{ $t->telco->name }} · {{ $t->subject }}
                    <div style="font-size:.875rem;opacity:.75">{{ $t->status->getLabel() }} · {{ $t->assignee?->name ?? 'Nobody assigned' }} · last activity {{ $t->last_activity_at?->diffForHumans() }}</div>
                    @if ($last = $t->messages->first())
                        <div style="font-size:.875rem;opacity:.75">Latest: {{ str($last->body)->limit(160) }}</div>
                    @endif
                </div>
            @empty
                <p style="opacity:.7">Nothing here.</p>
            @endforelse
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
