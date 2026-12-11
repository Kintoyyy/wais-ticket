<div class="wt-tl-wrap">
    <style>
        .wt-tl-wrap { display: grid; gap: .625rem; font-size: .8125rem; }
        .wt-tl-top { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: space-between; }
        .wt-tl-group { display: inline-flex; flex-wrap: wrap; gap: .25rem; align-items: center; }
        .wt-tl-btn { display: inline-flex; align-items: center; padding: .28rem .6rem; border-radius: .5rem; border: 1px solid rgb(128 128 128 / .25); background: transparent; font-size: .75rem; font-weight: 500; cursor: pointer; transition: background .12s; line-height: 1.25; }
        .wt-tl-btn:hover { background: rgb(128 128 128 / .1); }
        .wt-tl-btn:disabled { opacity: .35; cursor: default; }
        .wt-tl-btn.wt-active { background: #0f766e; border-color: #0f766e; color: #fff; }
        .wt-tl-select { padding: .26rem .5rem; border-radius: .5rem; border: 1px solid rgb(128 128 128 / .25); background: transparent; font-size: .75rem; max-width: 12rem; }
        .dark .wt-tl-select { background: #18181b; color: #f4f4f5; }
        .wt-tl-pill { display: inline-flex; align-items: center; gap: .35rem; padding: .2rem .55rem; border-radius: 999px; border: 1px solid rgb(128 128 128 / .22); background: transparent; font-size: .75rem; cursor: pointer; transition: opacity .15s, background .15s; }
        .wt-tl-pill:hover { background: rgb(128 128 128 / .08); }
        .wt-tl-pill.wt-off { opacity: .35; }
        .wt-tl-dot { width: .5rem; height: .5rem; border-radius: 999px; flex-shrink: 0; }
        .wt-tl-box { position: relative; border: 1px solid rgb(128 128 128 / .22); border-radius: .75rem; background: #fafafa; user-select: none; }
        .dark .wt-tl-box { background: #111317; border-color: rgb(255 255 255 / .1); }
        .wt-tl-scroll { max-height: 24rem; overflow-y: auto; scrollbar-width: thin; }
        .wt-tl-row { display: grid; grid-template-columns: 13.5rem 1fr; border-bottom: 1px solid rgb(128 128 128 / .12); min-height: 2.75rem; }
        .wt-tl-row:last-child { border-bottom: 0; }
        .wt-tl-row:hover { background: rgb(128 128 128 / .05); }
        .wt-tl-name { padding: .4rem .75rem; font-size: .75rem; display: flex; flex-direction: column; justify-content: center; gap: .18rem; border-right: 1px solid rgb(128 128 128 / .14); min-width: 0; }
        .wt-tl-name-top { display: flex; align-items: center; justify-content: space-between; gap: .35rem; min-width: 0; }
        .wt-tl-name-text { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; }
        .wt-tl-name a { text-decoration: none; }
        .wt-tl-name a:hover { text-decoration: underline; }
        .wt-tl-tickets { display: flex; flex-wrap: wrap; gap: .25rem; align-items: center; }
        .wt-tl-tk { display: inline-flex; align-items: center; gap: .22rem; padding: .04rem .35rem; border-radius: .35rem; background: rgb(59 130 246 / .14); color: #3b82f6; font-size: .66rem; font-weight: 600; text-decoration: none; }
        .wt-tl-tk:hover { background: rgb(59 130 246 / .24); }
        .wt-tl-tk.wt-done { background: rgb(34 197 94 / .14); color: #16a34a; }
        .dark .wt-tl-tk.wt-done { color: #4ade80; }
        .wt-tl-sub { font-size: .66rem; opacity: .6; flex-shrink: 0; }
        .wt-tl-track { position: relative; min-height: 2.75rem; overflow: hidden; }
        .wt-tl-grid { position: absolute; top: 0; bottom: 0; width: 1px; background: rgb(128 128 128 / .11); pointer-events: none; }
        .wt-tl-cross { position: absolute; top: 0; bottom: 0; width: 1px; background: rgb(148 163 184 / .5); pointer-events: none; z-index: 8; }
        .wt-tl-bar { position: absolute; height: .48rem; border-radius: 999px; opacity: .84; cursor: pointer; transition: opacity .12s, height .12s; z-index: 3; }
        .wt-tl-bar:hover, .wt-tl-bar.wt-hot { opacity: 1; height: .6rem; z-index: 6; }
        .wt-tl-pin { position: absolute; transform: translate(-50%, -50%); width: .58rem; height: .58rem; border-radius: 999px; border: 1.5px solid #fafafa; cursor: pointer; z-index: 5; transition: transform .12s; }
        .dark .wt-tl-pin { border-color: #111317; }
        .wt-tl-pin:hover, .wt-tl-pin.wt-hot { transform: translate(-50%, -50%) scale(1.35); z-index: 9; }
        .wt-tl-axis { display: grid; grid-template-columns: 13.5rem 1fr; border-top: 1px solid rgb(128 128 128 / .18); background: rgb(128 128 128 / .04); border-radius: 0 0 .75rem .75rem; }
        .wt-tl-axis-track { position: relative; height: 1.75rem; margin-inline: .5rem; }
        .wt-tl-tick { position: absolute; top: .35rem; transform: translateX(-50%); font-size: .6875rem; opacity: .68; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .wt-tl-tick:first-child { transform: translateX(0); }
        .wt-tl-tick:last-child { transform: translateX(-100%); }
        .wt-tl-tip { position: absolute; top: .5rem; width: min(21rem, calc(100% - 1rem)); padding: .6rem .75rem; border-radius: .65rem; background: #fff; border: 1px solid rgb(128 128 128 / .24); box-shadow: 0 10px 24px rgb(0 0 0 / .16); pointer-events: none; z-index: 30; display: grid; gap: .35rem; }
        .dark .wt-tl-tip { background: #18181b; border-color: rgb(255 255 255 / .14); box-shadow: 0 12px 28px rgb(0 0 0 / .5); }
        .wt-tl-tip-row { display: flex; gap: .45rem; align-items: flex-start; font-size: .75rem; line-height: 1.35; }
        .wt-tl-drawer { border: 1px solid rgb(128 128 128 / .22); border-radius: .75rem; padding: .7rem .9rem; background: rgb(128 128 128 / .04); display: grid; gap: .5rem; }
        .wt-tl-drawer-list { display: grid; gap: .45rem; max-height: 15rem; overflow-y: auto; }
        .wt-tl-drawer-item { display: flex; flex-wrap: wrap; gap: .3rem .55rem; align-items: center; padding-top: .45rem; border-top: 1px solid rgb(128 128 128 / .14); font-size: .8rem; }
        .wt-tl-drawer-item:first-child { padding-top: 0; border-top: 0; }
        .wt-tl-link { text-decoration: underline; font-weight: 500; }
        @media (max-width: 640px) {
            .wt-tl-row, .wt-tl-axis { grid-template-columns: 8rem 1fr; }
            .wt-tl-name { padding: .35rem .5rem; font-size: .7rem; }
        }
    </style>

    <div
        wire:key="tl-{{ $range }}-{{ $shift }}-{{ $window['endMs'] }}"
        x-data="{
            rawEvents: @js($events),
            viewStart: @js($window['startMs']),
            viewEnd: @js($window['endMs']),
            nowMs: @js($window['nowMs']),
            tz: @js($window['tz']),
            deviceFilter: '',
            filters: { alert: true, recovered: true, ticket: true, ops: true },
            hoverPct: null,
            hoverItem: null,
            pinned: null,

            get spanMs() { return Math.max(60000, this.viewEnd - this.viewStart) },

            get devices() {
                return [...new Set(this.rawEvents.map((e) => e.device).filter(Boolean))].sort((a, b) => a.localeCompare(b))
            },

            kindGroup(kind) {
                if (kind === 'alert') return 'alert'
                if (kind === 'recovered' || kind === 'resolved') return 'recovered'
                if (kind === 'ticket') return 'ticket'
                return 'ops'
            },

            colorFor(e) {
                if (e.kind === 'recovered' || e.kind === 'resolved') return '#22c55e'
                if (e.kind === 'alert') return e.severity === 'critical' ? '#ef4444' : '#f59e0b'
                if (e.kind === 'ticket') return '#3b82f6'
                return '#8b5cf6'
            },

            get scopedEvents() {
                return this.deviceFilter
                    ? this.rawEvents.filter((e) => e.device === this.deviceFilter)
                    : this.rawEvents
            },

            get filteredEvents() {
                return this.scopedEvents.filter((e) => {
                    if (! this.filters[this.kindGroup(e.kind)]) return false
                    const end = e.endMs ?? (e.ongoing ? this.nowMs : e.startMs)
                    return end >= this.viewStart && e.startMs <= this.viewEnd
                })
            },

            countFor(group) {
                return this.scopedEvents.filter((e) => this.kindGroup(e.kind) === group).length
            },

            pct(ms) {
                return ((ms - this.viewStart) / this.spanMs) * 100
            },

            barFor(e) {
                const rawEnd = e.endMs ?? Math.min(this.nowMs, this.viewEnd)
                const left = Math.max(0, this.pct(e.startMs))
                const right = Math.min(100, this.pct(rawEnd))
                return { left, width: Math.max(0.7, right - left) }
            },

            // Group alerts and tickets together by device (tickets without a device get their own row).
            get rows() {
                const map = new Map()

                for (const e of this.filteredEvents) {
                    let key, label, url, order
                    if (e.device) {
                        key = `dev-${e.device}`
                        label = e.device
                        url = e.deviceUrl
                        order = 0
                    } else if (e.lane === 'tickets') {
                        key = `tk-${e.ticketNumber || e.id}`
                        label = e.title.replace(/^Resolved:\s*/, '')
                        url = e.ticketUrl
                        order = 1
                    } else {
                        key = `ops-${e.id}`
                        label = e.title
                        url = e.url
                        order = 2
                    }

                    if (! map.has(key)) {
                        map.set(key, { key, label, url: url || null, order, alerts: [], tickets: [], ops: [], ticketBadges: new Map() })
                    }

                    const row = map.get(key)
                    if (! row.url && url) row.url = url

                    if (e.lane === 'alerts') {
                        row.alerts.push(e)
                    } else if (e.lane === 'tickets') {
                        row.tickets.push(e)
                    } else {
                        row.ops.push(e)
                    }

                    if (e.device && e.ticketNumber) {
                        const existing = row.ticketBadges.get(e.ticketNumber)
                        const done = e.kind === 'resolved' || (e.kind === 'ticket' && ! e.ongoing)
                        row.ticketBadges.set(e.ticketNumber, {
                            number: e.ticketNumber,
                            url: e.ticketUrl || existing?.url,
                            done: existing ? (existing.done || done) : done,
                        })
                    }
                }

                return [...map.values()]
                    .map((r) => {
                        const openAlerts = r.alerts.filter((a) => a.kind === 'alert' && a.ongoing).length
                        const hasBoth = r.alerts.length > 0 && r.tickets.length > 0
                        return {
                            ...r,
                            hasBoth,
                            sub: openAlerts > 0 ? `${openAlerts} open` : '',
                            badges: [...r.ticketBadges.values()],
                        }
                    })
                    .sort((a, b) => a.order - b.order || a.label.localeCompare(b.label))
            },

            mergeBars(items, topCss) {
                const spans = items.filter((e) => e.endMs !== null || e.ongoing)
                const merged = []
                for (const e of spans) {
                    const b = this.barFor(e)
                    const match = merged.find((m) => m.color === this.colorFor(e) && Math.abs(m.left - b.left) < 1.2 && Math.abs((m.left + m.width) - (b.left + b.width)) < 1.2)
                    if (match) {
                        match.items.push(e)
                    } else {
                        merged.push({ key: e.id, left: b.left, width: b.width, top: topCss, color: this.colorFor(e), items: [e] })
                    }
                }
                return merged
            },

            mergePins(items, topCss) {
                const pts = items.filter((e) => e.endMs === null && ! e.ongoing && e.startMs >= this.viewStart && e.startMs <= this.viewEnd)
                const grouped = []
                for (const e of pts) {
                    const p = this.pct(e.startMs)
                    const match = grouped.find((g) => Math.abs(g.pct - p) < 1.5)
                    if (match) {
                        match.items.push(e)
                    } else {
                        grouped.push({ key: e.id, pct: p, top: topCss, color: this.colorFor(e), items: [e] })
                    }
                }
                return grouped
            },

            barsForRow(row) {
                if (row.hasBoth) {
                    return [
                        ...this.mergeBars(row.alerts, '30%'),
                        ...this.mergeBars(row.tickets, '70%'),
                    ]
                }
                return this.mergeBars([...row.alerts, ...row.tickets, ...row.ops], '50%')
            },

            pinsForRow(row) {
                if (row.hasBoth) {
                    return [
                        ...this.mergePins(row.alerts, '30%'),
                        ...this.mergePins(row.tickets, '70%'),
                    ]
                }
                return this.mergePins([...row.alerts, ...row.tickets, ...row.ops], '50%')
            },

            get ticks() {
                const count = 5
                const list = []
                const shortSpan = this.spanMs <= 36 * 3600 * 1000
                for (let i = 0; i <= count; i++) {
                    const ms = this.viewStart + (this.spanMs * i) / count
                    list.push({ pct: (i / count) * 100, label: this.formatTick(ms, shortSpan) })
                }
                return list
            },

            formatTick(ms, shortSpan) {
                try {
                    return new Intl.DateTimeFormat('en-US', shortSpan
                        ? { timeZone: this.tz, hour: 'numeric', minute: '2-digit' }
                        : { timeZone: this.tz, month: 'short', day: 'numeric' }
                    ).format(new Date(ms))
                } catch { return '' }
            },

            formatTime(ms) {
                try {
                    return new Intl.DateTimeFormat('en-US', {
                        timeZone: this.tz, month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
                    }).format(new Date(ms))
                } catch { return '' }
            },

            onMove(e) {
                const rect = e.currentTarget.getBoundingClientRect()
                this.hoverPct = Math.max(0, Math.min(100, ((e.clientX - rect.left) / rect.width) * 100))
            },

            pin(items) {
                this.pinned = { time: this.formatTime(items[0].startMs), items }
            },
        }"
        class="wt-tl-wrap"
    >
        <div class="wt-tl-top">
            <div class="wt-tl-group">
                @foreach ($ranges as $key => $info)
                    <button type="button" wire:click="setRange('{{ $key }}')" @class(['wt-tl-btn', 'wt-active' => $range === $key])>{{ $info['label'] }}</button>
                @endforeach
                <button type="button" class="wt-tl-btn" wire:click="pan(1)" title="Earlier">←</button>
                <button type="button" class="wt-tl-btn" wire:click="pan(-1)" @disabled($shift === 0) title="Later">→</button>
                @if ($shift > 0)
                    <button type="button" class="wt-tl-btn" wire:click="resetWindow">Today</button>
                @endif
            </div>

            <div class="wt-tl-group">
                <button type="button" class="wt-tl-pill" :class="{ 'wt-off': ! filters.alert }" x-on:click="filters.alert = ! filters.alert">
                    <span class="wt-tl-dot" style="background:#ef4444"></span>
                    <span>Alerts (<span x-text="countFor('alert')"></span>)</span>
                </button>
                <button type="button" class="wt-tl-pill" :class="{ 'wt-off': ! filters.recovered }" x-on:click="filters.recovered = ! filters.recovered">
                    <span class="wt-tl-dot" style="background:#22c55e"></span>
                    <span>Recovered (<span x-text="countFor('recovered')"></span>)</span>
                </button>
                <button type="button" class="wt-tl-pill" :class="{ 'wt-off': ! filters.ticket }" x-on:click="filters.ticket = ! filters.ticket">
                    <span class="wt-tl-dot" style="background:#3b82f6"></span>
                    <span>Tickets (<span x-text="countFor('ticket')"></span>)</span>
                </button>
                <button type="button" class="wt-tl-pill" x-show="countFor('ops') > 0" x-cloak :class="{ 'wt-off': ! filters.ops }" x-on:click="filters.ops = ! filters.ops">
                    <span class="wt-tl-dot" style="background:#8b5cf6"></span>
                    <span>Outages (<span x-text="countFor('ops')"></span>)</span>
                </button>
                <template x-if="devices.length > 1">
                    <select class="wt-tl-select" x-model="deviceFilter" aria-label="Filter by device">
                        <option value="">All devices</option>
                        <template x-for="dev in devices" :key="dev">
                            <option :value="dev" x-text="dev"></option>
                        </template>
                    </select>
                </template>
            </div>
        </div>

        <div class="wt-tl-box" x-on:mouseleave="hoverPct = null; hoverItem = null">
            <div class="wt-tl-scroll">
                <template x-for="row in rows" :key="row.key">
                    <div class="wt-tl-row">
                        <div class="wt-tl-name" :title="row.label">
                            <div class="wt-tl-name-top">
                                <template x-if="row.url">
                                    <a class="wt-tl-name-text" :href="row.url" x-text="row.label"></a>
                                </template>
                                <template x-if="! row.url">
                                    <span class="wt-tl-name-text" x-text="row.label"></span>
                                </template>
                                <span class="wt-tl-sub" x-show="row.sub" x-text="row.sub"></span>
                            </div>
                            <div class="wt-tl-tickets" x-show="row.badges.length > 0">
                                <template x-for="tk in row.badges" :key="tk.number">
                                    <a class="wt-tl-tk" :class="{ 'wt-done': tk.done }" :href="tk.url" x-text="tk.number"></a>
                                </template>
                            </div>
                        </div>
                        <div class="wt-tl-track" x-on:mousemove="onMove($event)">
                            <template x-for="(tick, idx) in ticks" :key="idx">
                                <div class="wt-tl-grid" :style="`left:${tick.pct}%`"></div>
                            </template>
                            <template x-if="hoverPct !== null">
                                <div class="wt-tl-cross" :style="`left:${hoverPct}%`"></div>
                            </template>
                            <template x-for="bar in barsForRow(row)" :key="bar.key">
                                <div
                                    class="wt-tl-bar"
                                    :class="{ 'wt-hot': hoverItem && hoverItem.key === bar.key }"
                                    :style="`left:${bar.left}%;width:${bar.width}%;top:${bar.top};transform:translateY(-50%);background:${bar.color}`"
                                    x-on:mouseenter="hoverItem = { key: bar.key, pct: bar.left, items: bar.items }"
                                    x-on:mouseleave="hoverItem = null"
                                    x-on:click.stop="pin(bar.items)"
                                ></div>
                            </template>
                            <template x-for="pt in pinsForRow(row)" :key="pt.key">
                                <button
                                    type="button"
                                    class="wt-tl-pin"
                                    :class="{ 'wt-hot': hoverItem && hoverItem.key === pt.key }"
                                    :style="`left:${pt.pct}%;top:${pt.top};background:${pt.color}`"
                                    x-on:mouseenter="hoverItem = { key: pt.key, pct: pt.pct, items: pt.items }"
                                    x-on:mouseleave="hoverItem = null"
                                    x-on:click.stop="pin(pt.items)"
                                ></button>
                            </template>
                        </div>
                    </div>
                </template>
            </div>

            <template x-if="hoverItem">
                <div class="wt-tl-tip" :style="hoverItem.pct > 52 ? 'left:14rem' : 'right:.6rem'">
                    <div style="font-size:.72rem;font-weight:600;opacity:.7" x-text="formatTime(hoverItem.items[0].startMs)"></div>
                    <template x-for="item in hoverItem.items.slice(0, 4)" :key="item.id">
                        <div class="wt-tl-tip-row">
                            <span class="wt-tl-dot" style="margin-top:.32rem" :style="`background:${colorFor(item)}`"></span>
                            <div style="min-width:0;overflow-wrap:anywhere">
                                <div style="font-weight:600" x-text="item.title"></div>
                                <div style="opacity:.72" x-text="[item.device, item.detail, item.meta].filter(Boolean).join(' · ')"></div>
                            </div>
                        </div>
                    </template>
                    <div x-show="hoverItem.items.length > 4" style="font-size:.7rem;opacity:.65" x-text="`+${hoverItem.items.length - 4} more — click bar to view all`"></div>
                </div>
            </template>

            <div class="wt-tl-axis">
                <div style="padding:.35rem .75rem;font-size:.6875rem;opacity:.55">Device / ticket</div>
                <div class="wt-tl-axis-track">
                    <template x-for="(tick, idx) in ticks" :key="idx">
                        <span class="wt-tl-tick" :style="`left:${tick.pct}%`" x-text="tick.label"></span>
                    </template>
                </div>
            </div>
        </div>

        <div x-show="rows.length === 0" x-cloak style="text-align:center;padding:.35rem;opacity:.6;font-size:.8rem">
            Nothing recorded in this period.
        </div>

        <template x-if="pinned">
            <div class="wt-tl-drawer">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:.5rem">
                    <strong x-text="pinned.time"></strong>
                    <button type="button" class="wt-tl-btn" x-on:click="pinned = null">Close</button>
                </div>
                <div class="wt-tl-drawer-list">
                    <template x-for="item in pinned.items" :key="item.id">
                        <div class="wt-tl-drawer-item">
                            <span class="wt-tl-dot" :style="`background:${colorFor(item)}`"></span>
                            <strong x-text="item.title"></strong>
                            <span x-show="item.device" style="opacity:.8" x-text="item.device"></span>
                            <span x-show="item.detail" style="opacity:.75" x-text="item.detail"></span>
                            <span style="opacity:.68;font-size:.75rem" x-text="item.meta"></span>
                            <template x-if="item.ticketUrl">
                                <a class="wt-tl-link" :href="item.ticketUrl" x-text="item.ticketNumber || 'View ticket'"></a>
                            </template>
                            <template x-if="item.librenmsUrl">
                                <a class="wt-tl-link" :href="item.librenmsUrl" target="_blank" rel="noopener noreferrer">LibreNMS</a>
                            </template>
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>
</div>
