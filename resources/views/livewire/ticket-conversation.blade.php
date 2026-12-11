<div class="wt-thread" wire:poll.15s.visible="check"
    x-data="{
        root: null, log: null, staff: @js($staff), draft: '', busy: false, sending: false, dragging: false, following: true, unread: false, timer: null, looking: null,
        mentionables: @js($mentionables), mentionOpen: false, mentionQuery: '', mentionStart: -1, mentionIndex: 0,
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
        jump(id) {
            const el = this.root.querySelector('#wt-msg-' + id)
            if (! el) return
            this.following = false
            el.scrollIntoView({ behavior: 'smooth', block: 'center' })
            el.classList.remove('wt-flash')
            void el.offsetWidth
            el.classList.add('wt-flash')
        },
        focusBox() {
            this.$nextTick(() => this.root.querySelector('textarea')?.focus())
        },
        mentionMatches() {
            const q = this.mentionQuery.trim().toLowerCase()
            return this.mentionables.filter((p) => ! q || p.name.toLowerCase().includes(q)).slice(0, 6)
        },
        mentionCheck(e) {
            const el = e.target
            if (! el || ! this.mentionables.length) { this.mentionOpen = false; return }
            const before = el.value.slice(0, el.selectionStart ?? el.value.length)
            const match = before.match(/(?:^|[\s(\[{&#39;&quot;.,;!?])@([^\n@]{0,40})$/)
            if (! match) { this.mentionOpen = false; return }
            this.mentionQuery = match[1]
            this.mentionStart = before.length - match[1].length - 1
            const matches = this.mentionMatches()
            this.mentionOpen = matches.length > 0
            if (this.mentionIndex >= matches.length) this.mentionIndex = 0
        },
        mentionKey(e) {
            if (! this.mentionOpen) {
                if (e.key === 'Escape' && $wire.replyToId) { e.preventDefault(); $wire.cancelReply() }
                return
            }
            const matches = this.mentionMatches()
            if (! matches.length) { this.mentionOpen = false; return }
            if (e.key === 'ArrowDown') { e.preventDefault(); this.mentionIndex = (this.mentionIndex + 1) % matches.length }
            else if (e.key === 'ArrowUp') { e.preventDefault(); this.mentionIndex = (this.mentionIndex - 1 + matches.length) % matches.length }
            else if (e.key === 'Tab') { e.preventDefault(); this.pickMention(matches[this.mentionIndex]) }
            else if (e.key === 'Escape') { e.preventDefault(); this.mentionOpen = false }
        },
        pickMention(person) {
            const box = this.root.querySelector('textarea')
            if (! box || ! person || this.mentionStart < 0) return
            const end = box.selectionStart ?? box.value.length
            const insert = '@' + person.name + ' '
            const next = box.value.slice(0, this.mentionStart) + insert + box.value.slice(end)
            const caret = this.mentionStart + insert.length
            box.value = next
            box.dispatchEvent(new Event('input', { bubbles: true }))
            $wire.set('data.body', next, false)
            this.mentionOpen = false
            this.mentionQuery = ''
            this.mentionStart = -1
            this.mentionIndex = 0
            this.$nextTick(() => { box.focus(); box.setSelectionRange(caret, caret) })
        },
        enter(e) {
            if (this.mentionOpen) {
                const matches = this.mentionMatches()
                if (matches.length) { e.preventDefault(); this.pickMention(matches[this.mentionIndex]); return }
            }
            // Staff press Ctrl as well, so a half-written internal note is never sent to the company.
            if (e.isComposing || (this.staff ? ! (e.ctrlKey || e.metaKey) : e.shiftKey || ! matchMedia('(pointer: fine)').matches)) return
            e.preventDefault()
            this.send(this.$refs.form?.dataset.replyInternal === '1')
        },
        async send(internal) {
            if (this.busy || this.sending) return
            this.mentionOpen = false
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
    x-on:focus-reply.window="focusBox()"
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
        .wt-msg { align-self: flex-start; max-width: min(85%, 60rem); position: relative; padding-left: 2.75rem; border-radius: .75rem; transition: background-color .4s ease; }
        .wt-msg.wt-starts { margin-top: .75rem; }
        .wt-msg.wt-ours { align-self: flex-end; padding-left: 0; display: flex; flex-direction: column; align-items: flex-end; }
        .wt-msg.wt-flash { animation: wt-flash 1.4s ease; }
        @keyframes wt-flash { 0%, 25% { background: rgb(15 118 110 / .22); } 100% { background: transparent; } }
        .wt-face { position: absolute; left: 0; top: 0; width: 2.125rem; height: 2.125rem; border-radius: 999px; display: grid; place-items: center; background: #cbd5e1; color: #1e293b; font-size: .75rem; font-weight: 700; }
        .wt-face img, .wt-mini { width: 100%; height: 100%; border-radius: 999px; object-fit: cover; }
        .wt-mini { width: 1.375rem; height: 1.375rem; }
        .wt-meta { display: flex; flex-wrap: wrap; gap: 0 .5rem; font-size: .75rem; margin: 0 .25rem .25rem; opacity: .75; }
        .wt-meta strong { font-weight: 600; }
        .wt-row { display: flex; align-items: center; gap: .375rem; max-width: 100%; }
        .wt-ours .wt-row { flex-direction: row-reverse; }
        .wt-actions { display: flex; align-items: center; gap: .125rem; opacity: 0; transition: opacity .15s ease; flex-shrink: 0; }
        .wt-msg:hover .wt-actions, .wt-msg:focus-within .wt-actions { opacity: 1; }
        @media (pointer: coarse) { .wt-actions { opacity: .8; } }
        .wt-act { width: 1.75rem; height: 1.75rem; border-radius: 999px; display: grid; place-items: center; color: inherit; opacity: .65; transition: background-color .15s ease, opacity .15s ease, color .15s ease; }
        .wt-act:hover { opacity: 1; background: rgb(128 128 128 / .18); }
        .wt-act.wt-act-danger:hover { color: #ef4444; background: rgb(239 68 68 / .14); }
        .wt-act svg { width: 1rem; height: 1rem; }
        .wt-quote { display: inline-flex; flex-direction: column; align-items: flex-start; gap: .0625rem; max-width: min(100%, 28rem); margin-bottom: .25rem; padding: .375rem .625rem; border-radius: .625rem; border-left: 3px solid #0f766e; background: rgb(128 128 128 / .1); font-size: .75rem; text-align: left; cursor: pointer; transition: background-color .15s ease; }
        .wt-quote:hover { background: rgb(128 128 128 / .18); }
        .wt-quote.wt-quote-internal { border-left-color: #d97706; }
        .wt-quote strong { font-weight: 600; opacity: .85; }
        .wt-quote span { display: block; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; opacity: .75; }
        .wt-quote.wt-quote-unsent span { font-style: italic; }
        .wt-bubble { width: fit-content; max-width: 100%; padding: .5rem .875rem; border-radius: 1rem; background: #f1f5f9; border: 1px solid transparent; overflow-wrap: anywhere; font-size: .9375rem; }
        .dark .wt-bubble { background: #27272a; }
        .wt-ours .wt-bubble, .dark .wt-ours .wt-bubble { background: #0f766e; border-color: #0f766e; color: #fff; }
        .wt-starts:not(.wt-ours) .wt-bubble { border-top-left-radius: .25rem; }
        .wt-starts.wt-ours .wt-bubble { border-top-right-radius: .25rem; }
        .wt-internal .wt-bubble { background: #fef3c7; border: 1px dashed #b45309; color: #713f12; }
        .dark .wt-internal .wt-bubble { background: #3a2a0b; border-color: #d97706; color: #fde68a; }
        .wt-recovered .wt-bubble { background: #dcfce7; border-color: #16a34a; color: #14532d; }
        .dark .wt-recovered .wt-bubble { background: #052e16; border-color: #16a34a; color: #bbf7d0; }
        .wt-bubble.wt-unsent, .wt-ours .wt-bubble.wt-unsent, .dark .wt-ours .wt-bubble.wt-unsent, .wt-internal .wt-bubble.wt-unsent, .dark .wt-internal .wt-bubble.wt-unsent { background: transparent; border: 1px dashed rgb(128 128 128 / .45); color: inherit; opacity: .65; font-style: italic; font-size: .875rem; }
        .wt-mention { font-weight: 600; padding: .0625rem .25rem; border-radius: .375rem; background: rgb(15 118 110 / .14); color: #0f766e; }
        .dark .wt-mention { background: rgb(45 212 191 / .18); color: #5eead4; }
        .wt-ours .wt-mention { background: rgb(255 255 255 / .22); color: #fff; }
        .wt-internal .wt-mention { background: rgb(180 83 9 / .16); color: inherit; }
        .wt-mention-me { box-shadow: inset 0 0 0 1px currentColor; }
        .wt-reply { position: relative; border-top: 1px solid rgb(128 128 128 / .3); padding: .75rem; }
        .wt-replying { display: flex; align-items: center; gap: .5rem; margin-bottom: .5rem; padding: .375rem .625rem; border-radius: .5rem; border-left: 3px solid #0f766e; background: rgb(128 128 128 / .08); font-size: .8125rem; }
        .wt-replying.wt-replying-internal { border-left-color: #d97706; background: rgb(217 119 6 / .12); }
        .wt-replying-body { min-width: 0; flex: 1; }
        .wt-replying-body div { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; opacity: .75; font-size: .75rem; }
        .wt-mentions { position: absolute; left: .75rem; right: .75rem; bottom: calc(100% + .25rem); max-width: 22rem; z-index: 20; border-radius: .75rem; border: 1px solid rgb(128 128 128 / .3); background: #fff; box-shadow: 0 10px 25px rgb(0 0 0 / .16); padding: .25rem; overflow: hidden; }
        .dark .wt-mentions { background: #18181b; box-shadow: 0 10px 25px rgb(0 0 0 / .45); }
        .wt-mention-opt { width: 100%; display: flex; align-items: center; gap: .5rem; padding: .4375rem .625rem; border-radius: .5rem; font-size: .875rem; text-align: left; cursor: pointer; }
        .wt-mention-opt:hover, .wt-mention-opt.wt-active { background: rgb(15 118 110 / .14); }
        .wt-mention-opt small { margin-left: auto; font-size: .75rem; opacity: .65; }
        .wt-mention-ini { width: 1.375rem; height: 1.375rem; border-radius: 999px; display: grid; place-items: center; background: #cbd5e1; color: #1e293b; font-size: .6875rem; font-weight: 700; flex-shrink: 0; }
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
                <div id="wt-msg-{{ $row['id'] }}" wire:key="{{ $row['key'] }}" @class(['wt-msg', 'wt-ours' => $row['ours'], 'wt-starts' => $row['starts'], 'wt-internal' => $row['internal'], 'wt-recovered' => $row['recovered']])>
                    @if ($row['starts'])
                        @unless ($row['ours'])
                            <div class="wt-face" aria-hidden="true">@if ($row['avatar'])<img src="{{ $row['avatar'] }}" alt="">@else{{ str($row['name'])->explode(' ')->map(fn ($word) => mb_substr($word, 0, 1))->take(2)->implode('') }}@endif</div>
                        @endunless
                        <div class="wt-meta">
                            <strong>{{ $row['name'] }}</strong>
                            <span>{{ $row['at']->format('g:i A') }}</span>
                            @if ($row['internal'] && ! $row['unsent'])
                                <strong>Internal note: the company can't see this</strong>
                            @endif
                        </div>
                    @endif
                    @if ($row['replyTo'])
                        <button type="button" @class(['wt-quote', 'wt-quote-internal' => $row['replyTo']['internal'], 'wt-quote-unsent' => $row['replyTo']['unsent']]) x-on:click="jump({{ $row['replyTo']['id'] }})" title="Jump to message">
                            <strong>{{ $row['replyTo']['name'] }}</strong>
                            <span>{{ $row['replyTo']['preview'] }}</span>
                        </button>
                    @endif
                    <div class="wt-row">
                        @if ($row['unsent'])
                            <div class="wt-bubble wt-unsent" title="{{ $row['at']->format('M j, Y g:i A') }}">
                                {{ $row['mine'] ? 'You unsent a message' : $row['name'].' unsent a message' }}
                            </div>
                        @else
                            <div class="wt-bubble" title="{{ $row['at']->format('M j, Y g:i A') }}">
                                <div class="wt-body">{!! $row['bodyHtml'] !!}</div>
                                @include('livewire.partials.files', ['files' => $row['files']])
                            </div>
                            @if ($row['canReply'] || $row['canUnsend'])
                                <div class="wt-actions">
                                    @if ($row['canReply'])
                                        <button type="button" class="wt-act" title="Reply" aria-label="Reply to message" wire:click="startReply({{ $row['id'] }})">
                                            <x-filament::icon icon="heroicon-m-arrow-uturn-left" />
                                        </button>
                                    @endif
                                    @if ($row['canUnsend'])
                                        <button type="button" class="wt-act wt-act-danger" title="Unsend" aria-label="Unsend message" wire:click="mountAction('unsend', { message: {{ $row['id'] }} })">
                                            <x-filament::icon icon="heroicon-m-trash" />
                                        </button>
                                    @endif
                                </div>
                            @endif
                        @endif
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
        <form class="wt-reply" x-ref="form" data-reply-internal="{{ ($replyTo['internal'] ?? false) ? '1' : '0' }}" x-on:submit.prevent="send($refs.form?.dataset.replyInternal === '1')" x-on:input="if (sending) draft = $event.target.value" x-on:form-processing-started="busy = true" x-on:form-processing-finished="busy = false">
            <button type="button" class="wt-unread" x-cloak x-show="unread" x-on:click="latest()">New message ↓</button>
            <div class="wt-mentions" role="listbox" aria-label="Tag a person" x-cloak x-show="mentionOpen" x-on:click.outside="mentionOpen = false">
                <template x-for="(person, idx) in mentionMatches()" :key="person.id">
                    <button type="button" role="option" class="wt-mention-opt" x-bind:class="{ 'wt-active': idx === mentionIndex }" x-on:mousedown.prevent="pickMention(person)" x-on:mouseenter="mentionIndex = idx">
                        <template x-if="person.avatar">
                            <img class="wt-mini" x-bind:src="person.avatar" alt="">
                        </template>
                        <template x-if="! person.avatar">
                            <span class="wt-mention-ini" x-text="person.name.split(/\s+/).map((w) => w[0] || '').slice(0, 2).join('').toUpperCase()"></span>
                        </template>
                        <span x-text="person.name"></span>
                        <small x-text="person.group"></small>
                    </button>
                </template>
            </div>
            @if ($replyTo)
                <div @class(['wt-replying', 'wt-replying-internal' => $replyTo['internal']])>
                    <div class="wt-replying-body">
                        <strong>Replying to {{ $replyTo['name'] }}</strong>@if ($replyTo['internal']) <small>(Internal note)</small>@endif
                        <div>{{ $replyTo['preview'] }}</div>
                    </div>
                    <x-filament::icon-button type="button" icon="heroicon-m-x-mark" color="gray" size="sm" wire:click="cancelReply" label="Cancel reply" tooltip="Cancel reply" />
                </div>
            @endif
            <div class="wt-fields">{{ $this->form }}</div>
            <div class="wt-send">
                <span class="wt-hint">{{ $staff ? 'Ctrl + Enter to reply · Type @ to tag' : 'Enter to send, Shift + Enter for a new line · Type @ to tag' }}</span>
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
                @if (! $staff || ! ($replyTo['internal'] ?? false))
                    <x-filament::button type="submit" icon="heroicon-m-paper-airplane" wire:target="send" x-bind:disabled="busy || sending">{{ $staff ? 'Reply to company' : 'Send' }}</x-filament::button>
                @endif
            </div>
        </form>
    @endif

    <x-filament-actions::modals />
</div>
