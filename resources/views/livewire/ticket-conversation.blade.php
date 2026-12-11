<div class="wt-thread" wire:poll.15s.visible="check"
    x-data="{
        root: null, log: null, staff: @js($staff), draft: '', busy: false, sending: false, dragging: false, following: true, unread: false, timer: null, looking: null,
        init() {
            this.root = this.$el
            this.log = this.$refs.log
            let count = this.log.childElementCount
            this.fit()
            this.latest()
            new ResizeObserver(() => this.fit()).observe(document.body)
            new ResizeObserver(() => this.following && this.latest()).observe(this.log)
            this.log.addEventListener('load', () => this.following && this.latest(), true)
            // New messages come into view, unless the reader has scrolled up to read older ones.
            new MutationObserver(() => {
                const now = this.log.childElementCount
                if (this.following) this.latest()
                else if (now > count) this.unread = true
                if (now > count) this.seen()
                count = now
            }).observe(this.log, { childList: true, subtree: true })
            this.seen()
            document.addEventListener('visibilitychange', () => this.seen())
            window.Echo ? this.listen() : window.addEventListener('EchoLoaded', () => this.listen(), { once: true })
        },
        listen() {
            window.Echo.private(@js($channel)).listen('.changed', () => {
                clearTimeout(this.timer)
                this.timer = setTimeout(() => $wire.live(), 150)
            }).listen('.seen', () => $wire.check())
        },
        // Only while they are really looking at the latest messages.
        seen() {
            clearTimeout(this.looking)
            this.looking = setTimeout(() => { if (! document.hidden && this.following) $wire.seen() }, 400)
        },
        // Where the box starts, so that it can end at the bottom of the screen.
        fit() { document.documentElement.style.setProperty('--wt-top', Math.round(this.root.getBoundingClientRect().top + window.scrollY) + 'px') },
        look() {
            this.following = this.log.scrollHeight - this.log.scrollTop - this.log.clientHeight < 60
            if (this.following && this.unread) { this.unread = false; this.seen() }
        },
        latest() { this.log.scrollTop = this.log.scrollHeight; this.following = true; this.unread = false },
        enter(e) {
            // Staff press Ctrl as well, so a half-written internal note is never sent to the company.
            if (e.isComposing || (this.staff ? ! (e.ctrlKey || e.metaKey) : e.shiftKey || ! matchMedia('(pointer: fine)').matches)) return
            e.preventDefault()
            this.send(false)
        },
        async send(internal) {
            if (this.busy || this.sending) return
            this.sending = true
            this.draft = ''
            const box = this.root.querySelector('textarea'), sent = box.value
            try { await $wire.send(internal) } finally { this.sending = false }
            // Keeps whatever they started typing while the last message was on its way.
            if (box.value === '' && this.draft.length > sent.length && this.draft.startsWith(sent)) $wire.set('data.body', this.draft.slice(sent.length), false)
        },
        picker() { return this.root.querySelector('.filepond--browser') },
        paste(e) {
            if (! e.clipboardData?.files.length || ! this.picker()) return
            e.preventDefault()
            const files = new DataTransfer()
            Array.from(e.clipboardData.files).forEach((f) => files.items.add(f))
            this.picker().files = files.files
            this.picker().dispatchEvent(new Event('change', { bubbles: true }))
        },
    }"
    x-on:ticket-changed.window="setTimeout(() => fit(), 100)" x-on:ticket-updated.window="setTimeout(() => fit(), 800)"
    x-on:message-sent.window="$nextTick(() => latest())"
    x-on:dragover="dragging = true" x-on:dragleave="if (! $el.contains($event.relatedTarget)) dragging = false" x-on:drop="dragging = false"
    x-bind:class="{ 'wt-dragging': dragging }">
    <style>
        .wt-thread { min-width: 0; display: flex; flex-direction: column; height: calc(100dvh - var(--wt-top, 10rem) - .75rem); min-height: 24rem; border: 1px solid rgb(128 128 128 / .3); border-radius: .875rem; overflow: hidden; background: #fff; }
        .dark .wt-thread { background: #18181b; }
        .wt-problem { border: 1px solid rgb(128 128 128 / .25); border-radius: .75rem; padding: .75rem 1rem; background: rgb(128 128 128 / .06); overflow-wrap: anywhere; }
        .wt-problem h3 { font-size: .8125rem; font-weight: 600; margin-bottom: .375rem; }
        .wt-problem h3 span { font-weight: 400; opacity: .7; }
        .wt-body { white-space: pre-line; line-height: 1.5; }
        .wt-answers { margin-top: .75rem; display: grid; gap: .25rem; font-size: .875rem; }
        .wt-answers dt { display: inline; opacity: .7; } .wt-answers dd { display: inline; font-weight: 500; }
        .wt-people { display: flex; flex-wrap: wrap; gap: .25rem 1rem; padding: .5rem 1rem; border-bottom: 1px solid rgb(128 128 128 / .3); font-size: .8125rem; }
        .wt-people > span { display: inline-flex; align-items: center; gap: .375rem; }
        .wt-people small { font-size: .75rem; opacity: .7; }
        .wt-dot { width: .5625rem; height: .5625rem; border-radius: 999px; border: 2px solid #94a3b8; }
        .wt-dot.wt-on { background: #16a34a; border-color: #16a34a; }
        .wt-seen { font-size: .75rem; opacity: .7; margin: .125rem .25rem 0; text-align: right; }
        .wt-list { flex: 1; min-height: 0; overflow-y: auto; overscroll-behavior: contain; display: flex; flex-direction: column; gap: .25rem; padding: 1rem; }
        .wt-list > * { flex-shrink: 0; }
        .wt-day { display: flex; align-items: center; gap: .75rem; margin-top: 1rem; font-size: .75rem; font-weight: 600; opacity: .7; }
        .wt-day::before, .wt-day::after { content: ''; flex: 1; height: 1px; background: currentColor; opacity: .25; }
        .wt-event { align-self: center; margin-block: .5rem; font-size: .75rem; opacity: .7; text-align: center; }
        /* Theirs on the left, ours on the right, each only as wide as it needs to be. */
        .wt-msg { align-self: flex-start; max-width: min(85%, 60rem); position: relative; padding-left: 2.75rem; }
        .wt-msg.wt-starts { margin-top: .75rem; }
        .wt-msg.wt-ours { align-self: flex-end; padding-left: 0; display: flex; flex-direction: column; align-items: flex-end; }
        .wt-face { position: absolute; left: 0; top: 0; width: 2.125rem; height: 2.125rem; border-radius: 999px; display: grid; place-items: center; background: #cbd5e1; color: #1e293b; font-size: .75rem; font-weight: 700; }
        .wt-face img, .wt-mini { width: 100%; height: 100%; border-radius: 999px; object-fit: cover; }
        .wt-mini { width: 1.375rem; height: 1.375rem; }
        .wt-meta { display: flex; flex-wrap: wrap; gap: 0 .5rem; font-size: .75rem; margin: 0 .25rem .25rem; opacity: .75; }
        .wt-meta strong { font-weight: 600; }
        .wt-bubble { width: fit-content; max-width: 100%; padding: .5rem .875rem; border-radius: 1rem; background: #f1f5f9; border: 1px solid transparent; overflow-wrap: anywhere; font-size: .9375rem; }
        .dark .wt-bubble { background: #27272a; }
        .wt-ours .wt-bubble, .dark .wt-ours .wt-bubble { background: #0f766e; border-color: #0f766e; color: #fff; }
        .wt-starts:not(.wt-ours) .wt-bubble { border-top-left-radius: .25rem; }
        .wt-starts.wt-ours .wt-bubble { border-top-right-radius: .25rem; }
        .wt-internal .wt-bubble { background: #fef3c7; border: 1px dashed #b45309; color: #713f12; }
        .dark .wt-internal .wt-bubble { background: #3a2a0b; border-color: #d97706; color: #fde68a; }
        .wt-recovered .wt-bubble { background: #dcfce7; border-color: #16a34a; color: #14532d; }
        .dark .wt-recovered .wt-bubble { background: #052e16; border-color: #16a34a; color: #bbf7d0; }
        .wt-reply { position: relative; border-top: 1px solid rgb(128 128 128 / .3); padding: .75rem; }
        .wt-fields { max-height: 35dvh; overflow-y: auto; padding: 2px; }
        .wt-fields .fi-sc { gap: .5rem; }
        .wt-fields textarea { max-height: 10rem; overflow-y: auto !important; }
        .wt-fields .filepond--item { max-width: 9rem; }
        /* The upload area stays out of the way until there is something in it. */
        .wt-thread:not(.wt-dragging) .wt-fields .fi-sc > *:has(.wt-attach):not(:has(.filepond--item, .fi-fo-field-wrp-error-message)) { position: absolute; width: 100%; height: 0; overflow: hidden; }
        .wt-send { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .5rem; align-items: center; justify-content: flex-end; }
        .wt-hint { margin-right: auto; padding-left: .25rem; font-size: .75rem; opacity: .65; }
        @media (pointer: coarse) { .wt-hint { display: none; } }
        .wt-unread { position: absolute; left: 50%; bottom: 100%; transform: translate(-50%, -.5rem); padding: .375rem 1rem; border-radius: 999px; background: #0f766e; color: #fff; font-size: .8125rem; font-weight: 600; white-space: nowrap; }
        .fi-page:has(.wt-thread) .fi-header-heading { font-size: 1.25rem; line-height: 1.75rem; }
        .fi-page:has(.wt-thread) .fi-header-subheading { margin-top: 0; font-size: .875rem; }
        .fi-page:has(.wt-thread) .fi-page-header-main-ctn { padding-top: 0; row-gap: .5rem; padding-bottom: 0; }
        @media (max-width: 1023px) { .fi-page:has(.wt-thread) .fi-page-header-main-ctn { padding-block: 1rem; } }
        /* On a big screen the title, buttons and details stay put while the conversation scrolls. */
        @media (min-width: 1024px) {
            .fi-page:has(.wt-thread) .fi-header { position: sticky; top: 4rem; z-index: 6; padding-block: 1rem; min-height: 5rem; background: var(--gray-50, #fafafa); }
            .dark .fi-page:has(.wt-thread) .fi-header { background: var(--gray-950, #09090b); }
            .wt-side { position: sticky; top: 9.5rem; max-height: calc(100dvh - 10.25rem); overflow-y: auto; scrollbar-width: thin; padding: 1px; }
        }
    </style>

    @if ($people)
        <div class="wt-people" aria-label="People in this conversation">
            @foreach ($people as $person)
                <span>@if ($person['avatar'])<img class="wt-mini" src="{{ $person['avatar'] }}" alt="">@endif<i @class(['wt-dot', 'wt-on' => $person['isOnline']])></i> {{ $person['name'] }} <small>{{ $person['note'] }}</small></span>
            @endforeach
        </div>
    @endif
    <div class="wt-list" x-ref="log" x-on:scroll="look()" role="log" aria-label="Conversation" tabindex="0">
        <div class="wt-problem" wire:key="problem">
            <h3>{{ $reportedBy }} <span>· {{ $ticket->created_at->timezone(config('app.display_timezone'))->format('M j, Y g:i A') }} · via {{ $ticket->source->getLabel() }}</span></h3>
            <div class="wt-body">{{ $ticket->description }}</div>
            @if ($answers)
                <dl class="wt-answers">
                    @foreach ($answers as $question => $answer)
                        <div><dt>{{ $question }}</dt> <dd>{{ $answer }}</dd></div>
                    @endforeach
                </dl>
            @endif
            @include('livewire.partials.files', ['files' => $files])
            @if ($receipt)
                <div class="wt-seen">{{ $receipt }}</div>
            @endif
        </div>
        @foreach ($timeline as $row)
            @if (isset($row['day']))
                <div class="wt-day" wire:key="{{ $row['key'] }}">{{ $row['day'] }}</div>
            @elseif (isset($row['event']))
                <div class="wt-event" wire:key="{{ $row['key'] }}">{{ $row['event'] }} · {{ $row['at']->format('g:i A') }}</div>
            @else
                <div wire:key="{{ $row['key'] }}" @class(['wt-msg', 'wt-ours' => $row['ours'], 'wt-starts' => $row['starts'], 'wt-internal' => $row['internal'], 'wt-recovered' => $row['recovered']])>
                    @if ($row['starts'])
                        @unless ($row['ours'])
                            <div class="wt-face" aria-hidden="true">@if ($row['avatar'])<img src="{{ $row['avatar'] }}" alt="">@else{{ str($row['name'])->explode(' ')->map(fn ($word) => mb_substr($word, 0, 1))->take(2)->implode('') }}@endif</div>
                        @endunless
                        <div class="wt-meta">
                            <strong>{{ $row['name'] }}</strong>
                            <span>{{ $row['at']->format('g:i A') }}</span>
                            @if ($row['internal'])
                                <strong>Internal note: the company can't see this</strong>
                            @endif
                        </div>
                    @endif
                    <div class="wt-bubble" title="{{ $row['at']->format('M j, Y g:i A') }}">
                        <div class="wt-body">{{ $row['body'] }}</div>
                        @include('livewire.partials.files', ['files' => $row['files']])
                    </div>
                    @if ($row['receipt'])
                        <div class="wt-seen">{{ $row['receipt'] }}</div>
                    @endif
                </div>
            @endif
        @endforeach
    </div>

    @if ($ticket->mergedInto)
        <div class="wt-reply">This ticket was merged into {{ $ticket->mergedInto->number }}. Please continue there.</div>
    @else
        <form class="wt-reply" x-on:submit.prevent="send(false)" x-on:input="if (sending) draft = $event.target.value" x-on:form-processing-started="busy = true" x-on:form-processing-finished="busy = false">
            <button type="button" class="wt-unread" x-cloak x-show="unread" x-on:click="latest()">New message ↓</button>
            <div class="wt-fields">{{ $this->form }}</div>
            <div class="wt-send">
                <span class="wt-hint">{{ $staff ? 'Ctrl + Enter to reply' : 'Enter to send, Shift + Enter for a new line' }}</span>
                <x-filament::icon-button type="button" icon="heroicon-o-paper-clip" color="gray" size="lg" wire:target="send" label="Add photos or files" tooltip="Add photos or files" x-on:click="picker()?.click()" />
                @if ($canImprove)
                    <x-filament::link tag="button" type="button" color="gray" size="sm" icon="heroicon-m-arrow-uturn-left" x-cloak x-show="$store.improved.can($wire, 'data.body')" x-on:click="$store.improved.undo($wire, 'data.body')">Undo</x-filament::link>
                    <x-filament::icon-button type="button" icon="heroicon-o-sparkles" color="gray" size="lg" wire:click="mountAction('improve')" label="Improve with AI" tooltip="Improve with AI" />
                @endif
                @if ($replies->isNotEmpty())
                    <x-filament::dropdown placement="top-end" width="sm" max-height="18rem">
                        <x-slot name="trigger">
                            <x-filament::icon-button type="button" icon="heroicon-o-chat-bubble-left-right" color="gray" size="lg" wire:target="insertReply" label="Saved replies" tooltip="Saved replies" />
                        </x-slot>
                        <x-filament::dropdown.list>
                            @foreach ($replies as $id => $title)
                                <x-filament::dropdown.list.item wire:target="insertReply" wire:key="r{{ $id }}" x-on:click="$wire.insertReply({{ $id }}); close()">{{ $title }}</x-filament::dropdown.list.item>
                            @endforeach
                        </x-filament::dropdown.list>
                    </x-filament::dropdown>
                @endif
                @if ($staff)
                    <x-filament::button type="button" color="gray" icon="heroicon-m-lock-closed" wire:target="send" x-on:click="send(true)" x-bind:disabled="busy || sending">Internal note</x-filament::button>
                @endif
                <x-filament::button type="submit" icon="heroicon-m-paper-airplane" wire:target="send" x-bind:disabled="busy || sending">{{ $staff ? 'Reply to company' : 'Send' }}</x-filament::button>
            </div>
        </form>
    @endif

    <x-filament-actions::modals />
</div>
