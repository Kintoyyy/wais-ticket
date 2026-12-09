<ol style="display:grid;gap:.875rem;font-size:.875rem;list-style:decimal;padding-left:1.25rem">
    <li>Install ntfy, which is free:
        <x-filament::link href="https://play.google.com/store/apps/details?id=io.heckel.ntfy" target="_blank">Android</x-filament::link> or
        <x-filament::link href="https://apps.apple.com/app/ntfy/id1625396347" target="_blank">iPhone</x-filament::link>.</li>
    <li>On an Android phone, <x-filament::link :href="$link">open this in ntfy</x-filament::link>. Otherwise, press + in ntfy and enter this name:
        <div x-data="{ copied: false }" style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin-top:.375rem">
            <code style="overflow-wrap:anywhere;padding:.25rem .5rem;border-radius:.375rem;background:rgb(128 128 128 / .15)">{{ $topic }}</code>
            <x-filament::link tag="button" type="button" icon="heroicon-m-clipboard" x-on:click="navigator.clipboard?.writeText({{ Js::from($topic) }}); copied = true"><span x-text="copied ? 'Copied' : 'Copy'">Copy</span></x-filament::link>
        </div>
        <div style="opacity:.7;margin-top:.25rem">Keep it private. Anyone who has it can read your alerts.@if (! str_contains(config('services.ntfy.url'), '//ntfy.sh')) Use the server {{ config('services.ntfy.url') }}.@endif</div></li>
    <li>On Android, open ntfy's settings and turn on <strong>Keep alerting for highest priority</strong>. It then rings like an alarm, even on silent, until you swipe the alert away. An iPhone on silent won't ring.</li>
    <li>Put your phone on silent and press <strong>Ring my phone</strong> to check.</li>
</ol>
