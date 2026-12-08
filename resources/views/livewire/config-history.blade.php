<div style="font-size:.875rem;display:grid;gap:.5rem;overflow-wrap:anywhere">
    @if (! $connection)
        <div style="opacity:.7">Connect Oxidized on the company's page to see config changes here.</div>
    @elseif ($error)
        <div style="opacity:.7">Oxidized: {{ $error }}</div>
    @elseif (! $versions)
        <div style="opacity:.7">Oxidized has no backups of this device.</div>
    @endif
    @foreach ($versions as $v)
        <div wire:key="v{{ $v['oid'] }}">
            <button type="button" wire:click="show('{{ $v['oid'] }}')" style="text-decoration:underline;text-align:left">
                {{ $v['at'] ? \Illuminate\Support\Carbon::createFromTimestamp($v['at'], $timezone)->format('M j, Y g:i A') : substr($v['oid'], 0, 8) }}
            </button>
            @if ($v['at'] && $v['at'] <= $opened && $v['at'] >= $opened - 86400)
                <strong style="color:#d97706">Changed in the day before this ticket</strong>
            @endif
            @if ($shown === $v['oid'] && ! $error)
                <button type="button" style="text-decoration:underline" x-on:click="window.dispatchEvent(new CustomEvent('preview-text', { detail: { name: 'Config change', diff: true, text: @js(implode("\n", $lines)) } }))">Open in a big window</button>
                <pre style="margin-top:.375rem;padding:.5rem;border-radius:.5rem;background:rgb(128 128 128 / .12);font-size:.75rem;line-height:1.5;overflow:auto;max-height:22rem">@forelse ($lines as $line)<span style="display:block;color:{{ str_starts_with($line, '+') ? '#16a34a' : (str_starts_with($line, '-') ? '#dc2626' : 'inherit') }}">{{ $line }}</span>@empty
Nothing changed.@endforelse</pre>
            @endif
        </div>
    @endforeach
</div>
