<div class="wt-vtl"
    x-data="{
        entries: @js($entries),
        expanded: {},
        dotColor(tone) {
            return { danger: '#ef4444', warning: '#f59e0b', success: '#22c55e', info: '#3b82f6', purple: '#8b5cf6', neutral: '#94a3b8' }[tone] || '#94a3b8'
        },
        toggle(id) {
            this.expanded[id] = ! this.expanded[id]
        },
    }"
>
    <style>
        .wt-vtl { display: grid; gap: .5rem; font-size: .8125rem; }
        .wt-vtl-list { position: relative; display: grid; gap: .55rem; padding-left: 1.15rem; max-height: 24rem; overflow-y: auto; scrollbar-width: thin; }
        .wt-vtl-list::before { content: ''; position: absolute; left: .32rem; top: .45rem; bottom: .45rem; width: 1.5px; background: rgb(128 128 128 / .25); }
        .wt-vtl-gap { font-size: .6875rem; opacity: .55; margin-bottom: .2rem; font-variant-numeric: tabular-nums; }
        .wt-vtl-row { position: relative; display: grid; gap: .12rem; }
        .wt-vtl-dot { position: absolute; left: -1.1rem; top: .32rem; width: .58rem; height: .58rem; border-radius: 999px; border: 2px solid #fff; }
        .dark .wt-vtl-dot { border-color: #18181b; }
        .wt-vtl-head { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: .15rem .5rem; }
        .wt-vtl-title { font-weight: 600; font-size: .8rem; line-height: 1.3; overflow-wrap: anywhere; }
        .wt-vtl-title.wt-green { color: #16a34a; }
        .dark .wt-vtl-title.wt-green { color: #4ade80; }
        .wt-vtl-time { font-size: .7rem; opacity: .6; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .wt-vtl-sub { font-size: .75rem; opacity: .72; line-height: 1.35; overflow-wrap: anywhere; }
        .wt-vtl-more { justify-self: start; padding: 0; border: 0; background: transparent; font-size: .72rem; text-decoration: underline; opacity: .75; cursor: pointer; }
        .wt-vtl-more:hover { opacity: 1; }
        .wt-vtl-items { display: grid; gap: .25rem; margin-top: .25rem; padding-left: .55rem; border-left: 2px solid rgb(128 128 128 / .2); font-size: .72rem; }
    </style>

    @if ($openAlerts > 0 || $recoveredAlerts > 0)
        <div style="display:flex;flex-wrap:wrap;gap:.5rem;font-size:.75rem;opacity:.85">
            @if ($openAlerts > 0)
                <span style="color:#ef4444;font-weight:600">{{ $openAlerts }} {{ str('alert')->plural($openAlerts) }} open</span>
            @endif
            @if ($recoveredAlerts > 0)
                <span style="color:#22c55e;font-weight:600">{{ $recoveredAlerts }} recovered</span>
            @endif
        </div>
    @endif

    <div class="wt-vtl-list">
        <template x-for="entry in entries" :key="entry.id">
            <div>
                <div class="wt-vtl-gap" x-show="entry.gap" x-text="entry.gap"></div>
                <div class="wt-vtl-row">
                    <span class="wt-vtl-dot" :style="`background:${dotColor(entry.tone)}`"></span>
                    <div class="wt-vtl-head">
                        <span class="wt-vtl-title" :class="{ 'wt-green': entry.tone === 'success' }" x-text="entry.title"></span>
                        <span class="wt-vtl-time" :title="entry.exact" x-text="entry.time"></span>
                    </div>
                    <div class="wt-vtl-sub" x-show="entry.subtitle" x-text="entry.subtitle"></div>
                    <template x-if="entry.items.length > 1">
                        <div>
                            <button type="button" class="wt-vtl-more" x-on:click="toggle(entry.id)" x-text="expanded[entry.id] ? 'Hide' : `See all ${entry.items.length}`"></button>
                            <div class="wt-vtl-items" x-show="expanded[entry.id]" x-cloak>
                                <template x-for="(sub, i) in entry.items" :key="i">
                                    <div>
                                        <span style="font-weight:500" x-text="sub.label"></span>
                                        <span style="opacity:.68" x-text="` · ${sub.meta}`"></span>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>

    @if ($relatedTickets || $relatedAlerts)
        <div style="margin-top:.35rem;padding-top:.65rem;border-top:1px solid rgb(128 128 128 / .2);display:grid;gap:.4rem">
            <div style="font-size:.75rem;font-weight:600;opacity:.78">Possibly related around the same time</div>

            @foreach ($relatedTickets as $rt)
                <div style="display:flex;align-items:flex-start;gap:.45rem;font-size:.75rem;line-height:1.35">
                    <span style="width:.48rem;height:.48rem;border-radius:999px;margin-top:.32rem;flex-shrink:0;background:{{ $rt['resolved'] ? '#22c55e' : '#3b82f6' }}"></span>
                    <div style="min-width:0;overflow-wrap:anywhere">
                        <a href="{{ $rt['url'] }}" style="font-weight:600;text-decoration:underline">{{ $rt['number'] }} · {{ $rt['subject'] }}</a>
                        <div style="opacity:.68;font-size:.7rem">{{ $rt['status'] }} · {{ $rt['when'] }}</div>
                    </div>
                </div>
            @endforeach

            @foreach ($relatedAlerts as $ra)
                <div style="display:flex;align-items:flex-start;gap:.45rem;font-size:.75rem;line-height:1.35">
                    <span style="width:.48rem;height:.48rem;border-radius:999px;margin-top:.32rem;flex-shrink:0;background:{{ $ra['open'] ? '#ef4444' : '#22c55e' }}"></span>
                    <div style="min-width:0;overflow-wrap:anywhere">
                        @if ($ra['url'])
                            <a href="{{ $ra['url'] }}" style="font-weight:600;text-decoration:underline">{{ $ra['device'] }}</a>
                        @else
                            <span style="font-weight:600">{{ $ra['device'] }}</span>
                        @endif
                        <span> · {{ $ra['rule'] }}@if ($ra['count'] > 1) ({{ $ra['count'] }})@endif</span>
                        <div style="opacity:.68;font-size:.7rem">{{ $ra['open'] ? 'Still down' : 'Recovered' }} · {{ $ra['when'] }}</div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
