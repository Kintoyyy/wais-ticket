{{-- Runs once, when a problem is first chosen: brings these questions into view on phones. --}}
<div x-data x-init="$nextTick(() => { const s = $el.closest('.fi-section'); if (s) { s.style.scrollMarginTop = '5rem'; s.scrollIntoView({ behavior: 'smooth', block: 'start' }) } })">
    @if (count($tickets))
        <div style="border-left:4px solid #2563eb;background:rgb(37 99 235 / .1);padding:.75rem 1rem;border-radius:.5rem">
            <strong>Is it one of these?</strong> Your company already has these open. You can add to one instead of reporting it again.
            <ul style="margin-top:.5rem;display:grid;gap:.375rem">
                @foreach ($tickets as $t)
                    <li><a href="{{ url('/portal/tickets/'.$t->id) }}" style="text-decoration:underline">{{ $t->number }} · {{ $t->subject }}</a> <span style="opacity:.7">{{ $t->status->portalLabel() }}</span></li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
