<div
    x-data="{
        steps: @js($steps), at: 0, open: false, box: null, card: '', root: null, before: null,
        get step() { return this.steps[this.at] },
        init() {
            this.root = this.$el
            this.before = document.activeElement
            // The lists on the dashboard load a moment after the page does.
            setTimeout(() => { this.open = true; this.show() }, 900)
            window.addEventListener('resize', () => this.open && this.place())
        },
        target() {
            const visible = (e) => e.getClientRects().length && e.getBoundingClientRect().width && getComputedStyle(e).visibility !== 'hidden' && e.getBoundingClientRect().right > 0 && e.getBoundingClientRect().left < innerWidth
            const found = this.step.heading
                ? [...document.querySelectorAll('.fi-ta-header-heading')].filter((e) => e.textContent.trim() === this.step.heading).map((e) => e.closest('.fi-ta'))
                : this.step.target ? [...document.querySelectorAll(this.step.target)] : []
            return found.filter(Boolean).find(visible)
        },
        show() {
            this.target()?.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' })
            // Once the card has been drawn with this step's words, so its size is known.
            setTimeout(() => { this.place(); this.$refs.next.focus({ preventScroll: true }) }, 50)
        },
        place() {
            const el = this.target()
            const { offsetWidth: w, offsetHeight: h } = this.$refs.card
            const center = `left:${Math.max(8, (innerWidth - w) / 2)}px;top:${Math.max(8, (innerHeight - h) / 2)}px`
            if (! el) { this.box = null; this.card = center; return }
            const r = el.getBoundingClientRect(), pad = 6, gap = 14
            const b = { x: Math.max(4, r.left - pad), y: Math.max(4, r.top - pad) }
            b.w = Math.min(innerWidth - 4, r.right + pad) - b.x
            b.h = Math.min(innerHeight - 4, r.bottom + pad) - b.y
            this.box = `left:${b.x}px;top:${b.y}px;width:${b.w}px;height:${b.h}px`
            const keep = (v, size, max) => Math.max(8, Math.min(v, max - size - 8))
            const left = keep(b.x, w, innerWidth), top = keep(b.y, h, innerHeight)
            if (innerWidth - b.x - b.w > w + gap * 2 && b.h < innerHeight / 2 && b.w < innerWidth / 2) this.card = `left:${b.x + b.w + gap}px;top:${top}px`
            else if (innerHeight - b.y - b.h > h + gap * 2) this.card = `left:${left}px;top:${b.y + b.h + gap}px`
            else if (b.y > h + gap * 2) this.card = `left:${left}px;top:${b.y - h - gap}px`
            else if (b.x > w + gap * 2) this.card = `left:${b.x - w - gap}px;top:${top}px`
            else this.card = center
        },
        go(by) {
            if (this.at + by >= this.steps.length) return this.close()
            this.at = Math.max(0, this.at + by)
            this.show()
        },
        close() {
            this.open = false
            history.replaceState(null, '', location.pathname)
            this.before?.focus?.({ preventScroll: true })
            $wire.finish()
        },
    }"
    x-on:keydown.escape.window="open && close()"
    x-on:keydown.arrow-right.window="open && go(1)"
    x-on:keydown.arrow-left.window="open && go(-1)">
    <style>
        .gd-back { position: fixed; inset: 0; z-index: 60; }
        .gd-back.gd-plain { background: rgb(0 0 0 / .6); }
        .gd-hole { position: fixed; z-index: 61; border-radius: .75rem; box-shadow: 0 0 0 200vmax rgb(0 0 0 / .6); outline: 2px solid #2dd4bf; pointer-events: none; transition: all .2s; }
        .gd-card { position: fixed; z-index: 62; width: min(23rem, calc(100vw - 1rem)); padding: 1.25rem; border-radius: 1rem; background: #fff; color: #18181b; box-shadow: 0 10px 40px rgb(0 0 0 / .3); }
        .dark .gd-card { background: #27272a; color: #fafafa; }
        .gd-card h2 { font-size: 1.0625rem; font-weight: 600; margin-bottom: .375rem; }
        .gd-card p { font-size: .9375rem; line-height: 1.5; }
        .gd-bar { display: flex; align-items: center; gap: .5rem; margin-top: 1rem; }
        .gd-bar > span { margin-right: auto; font-size: .8125rem; opacity: .7; }
        .gd-chat { display: grid; gap: .375rem; margin-bottom: 1rem; padding: .75rem; border-radius: .75rem; border: 1px solid rgb(128 128 128 / .3); font-size: .8125rem; }
        .gd-chat span { width: fit-content; max-width: 85%; padding: .375rem .75rem; border-radius: .75rem; background: rgb(128 128 128 / .18); }
        .gd-chat .gd-us { justify-self: end; background: #0f766e; color: #fff; }
        .gd-chat .gd-note { justify-self: end; background: #fef3c7; color: #713f12; border: 1px dashed #b45309; }
        .gd-chat small { justify-self: end; font-size: .6875rem; opacity: .7; }
        @media (prefers-reduced-motion: reduce) { .gd-hole { transition: none; } }
    </style>
    <div x-cloak x-show="open">
        <div class="gd-back" x-bind:class="{ 'gd-plain': ! box }"></div>
        <div class="gd-hole" x-show="box" x-bind:style="box"></div>
        <div class="gd-card" x-ref="card" x-bind:style="card" x-trap.noscroll="open" role="dialog" aria-modal="true" aria-labelledby="gd-title" aria-describedby="gd-text">
            <div class="gd-chat" x-show="step.picture === 'staff'" aria-hidden="true">
                <span>Customers can't connect</span>
                <span class="gd-us">We're checking the router now.</span>
                <span class="gd-note">Internal note: the PPPoE pool is full</span>
            </div>
            <div class="gd-chat" x-show="step.picture === 'company'" aria-hidden="true">
                <span class="gd-us">Customers can't connect</span>
                <small>Seen by support, 9:41 AM</small>
                <span>We're checking the router now.</span>
            </div>
            <h2 id="gd-title" x-text="step.title"></h2>
            <p id="gd-text" x-text="step.text"></p>
            <div class="gd-bar">
                <span x-text="`${at + 1} of ${steps.length}`"></span>
                <x-filament::button color="gray" size="sm" wire:target="finish" x-show="at === 0" x-on:click="close()">Skip</x-filament::button>
                <x-filament::button color="gray" size="sm" wire:target="finish" x-show="at > 0" x-on:click="go(-1)">Back</x-filament::button>
                <x-filament::button size="sm" wire:target="finish" x-ref="next" x-on:click="go(1)"><span x-text="at === 0 ? 'Start' : at === steps.length - 1 ? 'Done' : 'Next'"></span></x-filament::button>
            </div>
            <button type="button" x-show="at > 0 && at < steps.length - 1" x-on:click="close()" style="position:absolute;top:1rem;right:1rem;font-size:.8125rem;opacity:.7;text-decoration:underline">Skip</button>
        </div>
    </div>
</div>
