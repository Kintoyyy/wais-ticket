<div
    x-data="{
        show: false,
        busy: false,
        supported: 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window,
        key: @js($key),
        say(title, ok = true) { const n = new FilamentNotification().title(title); (ok ? n.success() : n.warning()).send() },
        remembers(name) { try { return localStorage.getItem(name) } catch { return null } },
        remember(name) { try { localStorage.setItem(name, '1') } catch {} },
        bytes() { const raw = atob(this.key.replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(raw, (c) => c.charCodeAt(0)) },
        async current() { return (await navigator.serviceWorker.getRegistration('/'))?.pushManager.getSubscription() ?? null },
        sameKey(sub) { const mine = this.bytes(), theirs = new Uint8Array(sub.options.applicationServerKey ?? []); return mine.length === theirs.length && mine.every((b, i) => b === theirs[i]) },
        check() { $wire.check(document.hidden ? '' : location.pathname.replace(/\/$/, '')) },
        listen() { window.Echo.private(@js($channel)).listen('.activity', () => this.check()) },
        async init() {
            window.Echo ? this.listen() : window.addEventListener('EchoLoaded', () => this.listen(), { once: true })
            // In case the live connection is down.
            setInterval(() => this.check(), 15000)
            document.addEventListener('visibilitychange', () => document.hidden || this.check())
            if (! this.supported) return
            if (Notification.permission === 'default') { this.show = ! this.remembers('alerts-later'); return }
            if (Notification.permission !== 'granted') return
            const sub = await this.current()
            // Ties this device to whoever is signed in now, and renews it if our key changed.
            if (sub) this.sameKey(sub) ? await $wire.subscribe(sub.endpoint) : await this.connect()
        },
        async connect() {
            await navigator.serviceWorker.register('/sw.js')
            const ready = await navigator.serviceWorker.ready
            const old = await ready.pushManager.getSubscription()
            if (old && ! this.sameKey(old)) { await $wire.unsubscribe(old.endpoint); await old.unsubscribe() }
            const sub = await ready.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.bytes() })
            await $wire.subscribe(sub.endpoint)
        },
        async turnOn() {
            this.busy = true
            try {
                if (await Notification.requestPermission() !== 'granted') { this.say('Your browser is blocking alerts. Allow notifications for this site, then try again.', false); return }
                await this.connect()
                this.show = false
                this.say('Alerts are on for this device')
            } catch { this.say('Alerts could not be turned on for this device', false) } finally { this.busy = false }
        },
        async toggle() {
            if (! this.supported) { this.say(/iPhone|iPad/.test(navigator.userAgent) ? 'On iPhone, add Wais Ticket to your Home Screen first, then open it from there' : 'This browser does not support alerts', false); return }
            const sub = await this.current()
            if (! sub || Notification.permission !== 'granted') return this.turnOn()
            await $wire.unsubscribe(sub.endpoint)
            await sub.unsubscribe()
            this.say('Alerts are off for this device')
        },
        later() { this.show = false; this.remember('alerts-later') },
    }"
    x-on:toggle-alerts.window="toggle()">
    <div x-cloak x-show="show" style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:center;justify-content:space-between;margin-top:1rem;padding:.75rem 1rem;border-radius:.75rem;background:rgb(13 148 136 / .12);font-size:.875rem">
        <span>{{ $staff ? 'Get an alert on this device when a ticket comes in or a company replies.' : 'Get an alert on this device when we reply.' }}</span>
        <span style="display:flex;gap:.5rem">
            <x-filament::button size="sm" x-on:click="turnOn()" x-bind:disabled="busy">Turn on</x-filament::button>
            <x-filament::button size="sm" color="gray" x-on:click="later()">Not now</x-filament::button>
        </span>
    </div>
</div>
