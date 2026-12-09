<x-filament::modal id="file-preview" width="7xl" :close-button="true">
    <x-slot name="heading"><span id="file-preview-name">File</span></x-slot>
    <div
        x-data="{
            kind: '', url: '', name: '', loading: false, failed: false, files: [], at: 0, viewer: null, blob: null, copied: false, text: '', turn: 0,
            init() {
                document.addEventListener('click', (e) => {
                    const link = e.target.closest?.('a[data-preview]')
                    if (! link || e.ctrlKey || e.metaKey || e.shiftKey || e.button) return
                    e.preventDefault()
                    // A file can be both in the chat and in the list beside it.
                    const links = [...new Map([...document.querySelectorAll('a[data-preview]')].map((a) => [a.href, a])).values()]
                    this.files = links.map((a) => ({ url: a.href, name: a.dataset.name, kind: a.dataset.preview }))
                    this.go(links.findIndex((a) => a.href === link.href))
                    this.$dispatch('open-modal', { id: 'file-preview' })
                })
                window.addEventListener('preview-text', (e) => {
                    this.files = []
                    this.start(e.detail.name, 'text', '')
                    this.$dispatch('open-modal', { id: 'file-preview' })
                    this.write(e.detail.text, e.detail.diff)
                })
                window.addEventListener('modal-closed', (e) => e.detail?.id === 'file-preview' && this.clear())
                window.addEventListener('keydown', (e) => {
                    if (! this.kind || e.target.closest?.('.cm-editor, input, textarea')) return
                    if (e.key === 'ArrowRight') this.go(this.at + 1)
                    if (e.key === 'ArrowLeft') this.go(this.at - 1)
                })
            },
            clear() {
                this.turn++
                this.viewer?.destroy(); this.viewer = null
                if (this.blob) URL.revokeObjectURL(this.blob)
                this.blob = null; this.kind = ''; this.text = ''; this.failed = false
            },
            start(name, kind, url) {
                this.clear()
                this.name = name; this.url = url; this.kind = kind
                document.getElementById('file-preview-name').textContent = name
            },
            async go(index) {
                const file = this.files[index]
                if (! file) return
                this.at = index
                this.start(file.name, file.kind, file.url)
                if (! ['text', 'pdf', 'video'].includes(file.kind)) return
                const turn = this.turn
                this.loading = true
                try {
                    const response = await fetch(file.url)
                    if (! response.ok) throw new Error()
                    if (file.kind === 'text') { const text = await response.text(); if (turn === this.turn) await this.write(text) }
                    else { const data = await response.blob(); if (turn === this.turn) this.blob = URL.createObjectURL(new Blob([data], { type: file.kind === 'pdf' ? 'application/pdf' : 'video/mp4' })) }
                } catch { if (turn === this.turn) this.failed = true } finally { if (turn === this.turn) this.loading = false }
            },
            async write(text, diff = false) {
                const turn = this.turn
                this.text = text
                const { show } = await import(@js('/js/code-viewer.js?v='.filemtime(public_path('js/code-viewer.js'))))
                if (turn !== this.turn) return
                this.viewer = Alpine.raw(show(this.$refs.code, text, { name: this.name, diff }))
            },
            async copy() { await navigator.clipboard.writeText(this.text); this.copied = true; setTimeout(() => this.copied = false, 1500) },
        }">
        <style>
            /* The files people click to get here. */
            .wt-files { display: flex; flex-wrap: wrap; align-items: flex-start; gap: .5rem; margin-top: .5rem; }
            .wt-files img { height: 8rem; width: 8rem; object-fit: cover; border-radius: .5rem; }
            .wt-files a.wt-file { padding: .375rem .75rem; border: 1px solid currentColor; border-radius: .5rem; font-size: .8125rem; }
            .fp-stage { height: 70dvh; display: grid; place-items: center; border-radius: .5rem; background: rgb(128 128 128 / .1); overflow: hidden; position: relative; }
            .fp-stage > img, .fp-stage > video { max-width: 100%; max-height: 70dvh; object-fit: contain; }
            /* Graphs are see-through, with dark text. */
            .fp-stage > img, .wt-files img { background: #fff; }
            .fp-stage > iframe, .fp-stage > .fp-code { width: 100%; height: 100%; border: 0; min-width: 0; }
            .fp-code { position: absolute; inset: 0; text-align: left; }
            .fp-bar { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .75rem; align-items: center; }
            .fp-bar .fp-gap { margin-left: auto; }
        </style>
        <div class="fp-stage">
            <template x-if="kind === 'image' && ! failed"><img x-bind:src="url" x-bind:alt="name" x-on:error="failed = true"></template>
            <template x-if="kind === 'video' && blob"><video x-bind:src="blob" controls></video></template>
            <template x-if="kind === 'pdf' && blob"><iframe x-bind:src="blob" x-bind:title="name"></iframe></template>
            <div class="fp-code" x-ref="code" x-show="kind === 'text' && ! failed"></div>
            <span x-cloak x-show="loading">Loading…</span>
            <span x-cloak x-show="failed || kind === 'other'">This file can't be shown here. Download it instead.</span>
        </div>
        <div class="fp-bar">
            <x-filament::button color="gray" size="sm" icon="heroicon-m-chevron-left" x-show="files.length > 1" x-bind:disabled="at === 0" x-on:click="go(at - 1)">Previous</x-filament::button>
            <x-filament::button color="gray" size="sm" icon="heroicon-m-chevron-right" icon-position="after" x-show="files.length > 1" x-bind:disabled="at >= files.length - 1" x-on:click="go(at + 1)">Next</x-filament::button>
            <span x-show="files.length > 1" x-text="`${at + 1} of ${files.length}`" style="font-size:.875rem;opacity:.7"></span>
            <span class="fp-gap"></span>
            <x-filament::button color="gray" size="sm" icon="heroicon-m-magnifying-glass" x-show="kind === 'text'" x-on:click="viewer?.search()">Find</x-filament::button>
            <x-filament::button color="gray" size="sm" icon="heroicon-m-clipboard" x-show="kind === 'text'" x-on:click="copy()"><span x-text="copied ? 'Copied' : 'Copy'">Copy</span></x-filament::button>
            <x-filament::button tag="a" size="sm" icon="heroicon-m-arrow-down-tray" x-show="url" x-bind:href="url" x-bind:download="name">Download</x-filament::button>
        </div>
    </div>
</x-filament::modal>
