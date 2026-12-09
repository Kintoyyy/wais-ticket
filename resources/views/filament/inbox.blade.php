@php
    use App\Filament\Admin\Pages\Settings\EmailSettings;
    use App\Filament\Admin\Resources\TicketResource;
    use App\Services\Mail\ResendInbox;
    use Illuminate\Support\Carbon;
@endphp
<x-filament-panels::page>
    @if (! $isOn)
        <x-filament::section heading="The inbox isn't connected yet">
            <p>Once it is, emails to your support address show up here and you can answer them.</p>
            @if (EmailSettings::canAccess())
                <x-filament::button tag="a" :href="EmailSettings::getUrl()" style="margin-top:1rem">Connect it in Settings</x-filament::button>
            @else
                <p>Ask an admin to connect it in Settings.</p>
            @endif
        </x-filament::section>
    @else
        <div @class(['wt-mail', 'wt-reading' => $thread]) wire:poll.30s.visible="look"
            x-data="{ fit() { document.documentElement.style.setProperty('--wt-mail-top', Math.round(this.$el.getBoundingClientRect().top + window.scrollY) + 'px') } }" x-init="fit(); new ResizeObserver(() => fit()).observe(document.body)">
            <style>
                .wt-mail { display: grid; grid-template-columns: minmax(0, 1fr); height: calc(100dvh - var(--wt-mail-top, 10rem) - .75rem); min-height: 28rem; border: 1px solid rgb(128 128 128 / .3); border-radius: .875rem; overflow: hidden; background: #fff; }
                .dark .wt-mail { background: #18181b; }
                .wt-mail > section { min-width: 0; min-height: 0; display: flex; flex-direction: column; }
                .wt-mail:not(.wt-reading) .wt-open, .wt-mail.wt-reading .wt-box { display: none; }
                @media (min-width: 1024px) {
                    .wt-mail { grid-template-columns: minmax(20rem, 26rem) minmax(0, 1fr); }
                    .wt-mail .wt-box, .wt-mail .wt-open { display: flex !important; }
                    .wt-box { border-right: 1px solid rgb(128 128 128 / .3); }
                    .wt-back { display: none !important; }
                }
                .wt-find { padding: .75rem; display: grid; gap: .625rem; border-bottom: 1px solid rgb(128 128 128 / .3); }
                .wt-folders { display: flex; gap: .25rem; overflow-x: auto; scrollbar-width: none; }
                .wt-folders button { padding: .25rem .75rem; border-radius: 999px; font-size: .8125rem; font-weight: 500; white-space: nowrap; opacity: .75; }
                .wt-folders button:hover { background: rgb(128 128 128 / .12); }
                .wt-folders button[aria-current] { background: #0f766e; color: #fff; opacity: 1; }
                .wt-rows { flex: 1; overflow-y: auto; overscroll-behavior: contain; }
                .wt-row { display: block; width: 100%; text-align: left; padding: .75rem 1rem .75rem 1.5rem; border-bottom: 1px solid rgb(128 128 128 / .18); position: relative; }
                .wt-row:hover { background: rgb(128 128 128 / .08); }
                .wt-row[aria-current] { background: rgb(15 118 110 / .12); }
                .wt-row.wt-new::before { content: ''; position: absolute; left: .625rem; top: 1.125rem; width: .5rem; height: .5rem; border-radius: 999px; background: #0d9488; }
                .wt-row > div { display: flex; gap: .5rem; align-items: baseline; justify-content: space-between; }
                .wt-who { font-size: .9375rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
                .wt-about { font-size: .875rem; opacity: .8; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
                .wt-new .wt-who, .wt-new .wt-about { font-weight: 700; opacity: 1; }
                .wt-small { font-size: .75rem; opacity: .7; white-space: nowrap; }
                .wt-tags { display: flex; flex-wrap: wrap; gap: .375rem; margin-top: .375rem; }
                .wt-none { padding: 3rem 1.5rem; text-align: center; opacity: .7; }
                .wt-none svg { width: 2.5rem; margin: 0 auto .75rem; opacity: .5; }
                .wt-top { padding: .75rem 1rem; border-bottom: 1px solid rgb(128 128 128 / .3); display: flex; gap: .5rem; align-items: flex-start; }
                .wt-top h2 { flex: 1; min-width: 0; font-size: 1.0625rem; font-weight: 600; overflow-wrap: anywhere; padding-top: .25rem; }
                .wt-sort { display: flex; flex-wrap: wrap; gap: .5rem .75rem; align-items: center; padding: .625rem 1rem; border-bottom: 1px solid rgb(128 128 128 / .3); font-size: .875rem; background: rgb(128 128 128 / .06); }
                .wt-sort.wt-waits { background: #fef3c7; color: #713f12; }
                .dark .wt-sort.wt-waits { background: #3a2a0b; color: #fde68a; }
                .wt-sort > span { margin-right: auto; overflow-wrap: anywhere; }
                .wt-letters { flex: 1; overflow-y: auto; overscroll-behavior: contain; padding: 1rem; display: flex; flex-direction: column; gap: .75rem; }
                .wt-letter { flex-shrink: 0; border: 1px solid rgb(128 128 128 / .25); border-radius: .75rem; overflow: hidden; }
                .wt-letter.wt-mine { border-color: rgb(13 148 136 / .5); }
                .wt-letter header { display: flex; gap: .75rem; padding: .625rem .875rem; align-items: center; background: rgb(128 128 128 / .06); }
                .wt-letter.wt-mine header { background: rgb(13 148 136 / .1); }
                .wt-initials { flex: none; width: 2.125rem; height: 2.125rem; border-radius: 999px; display: grid; place-items: center; background: #cbd5e1; color: #1e293b; font-size: .75rem; font-weight: 700; }
                .wt-initials img { width: 100%; height: 100%; border-radius: 999px; object-fit: cover; }
                .wt-mine .wt-initials { background: #0f766e; color: #fff; }
                .wt-letter header > div { flex: 1; min-width: 0; font-size: .875rem; overflow-wrap: anywhere; }
                .wt-letter header small { display: block; font-size: .75rem; opacity: .7; }
                .wt-text { padding: .875rem; white-space: pre-wrap; overflow-wrap: anywhere; font-size: .9375rem; line-height: 1.5; }
                .wt-html { background: #fff; padding: .875rem; }
                .wt-html iframe { display: block; width: 100%; height: 6rem; border: 0; color-scheme: light; }
                .wt-letter footer { padding: 0 .875rem .75rem; }
                .wt-answer { border-top: 1px solid rgb(128 128 128 / .3); padding: .75rem; }
                .wt-answer .wt-fields { max-height: 35dvh; overflow-y: auto; padding: 2px; }
                .wt-answer .wt-fields .fi-sc { gap: .5rem; }
                .wt-answer .filepond--item { max-width: 9rem; }
                .wt-answer .wt-fields .fi-sc > *:has(.wt-attach):not(:has(.filepond--item, .fi-fo-field-wrp-error-message)) { position: absolute; width: 100%; height: 0; overflow: hidden; }
                .wt-answer .wt-send { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .5rem; align-items: center; justify-content: flex-end; }
                .wt-clip { display: inline-block; width: .875rem; height: .875rem; vertical-align: -.125rem; }
                .wt-answer .wt-hint { flex: 1 1 100%; font-size: .75rem; opacity: .7; overflow-wrap: anywhere; }
                .fi-page:has(.wt-mail) .fi-page-header-main-ctn { row-gap: .75rem; padding-block: 1rem 0; }
            </style>

            <section class="wt-box" aria-label="Emails">
                <div class="wt-find">
                    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                        <x-filament::input type="search" wire:model.live.debounce.500ms="search" placeholder="Search emails" aria-label="Search emails" />
                    </x-filament::input.wrapper>
                    <nav class="wt-folders" aria-label="Folders">
                        @foreach ($folders as $key => $label)
                            <button type="button" wire:click="show('{{ $key }}')" @if ($folder === $key) aria-current="page" @endif>{{ $label }}</button>
                        @endforeach
                    </nav>
                </div>
                <div class="wt-rows">
                    @if ($threads['problem'])
                        <div class="wt-none" role="alert">{{ $threads['problem'] }}</div>
                    @endif
                    @foreach ($threads['data'] as $row)
                        @php([$name, $address] = ResendInbox::person($folder === 'sent' ? ($row['to'][0] ?? '') : $row['from']))
                        <button type="button" wire:key="t{{ $row['id'] }}" wire:click="open('{{ $row['id'] }}')" @class(['wt-row', 'wt-new' => ! $row['read']]) @if ($thread === $row['id']) aria-current="true" @endif>
                            <div>
                                <span class="wt-who">{{ $folder === 'sent' ? 'To: ' : '' }}{{ $name }} @if ($row['email_count'] > 1)<span class="wt-small">{{ $row['email_count'] }}</span>@endif</span>
                                <span class="wt-small">@if ($row['has_attachment'])<x-filament::icon icon="heroicon-m-paper-clip" class="wt-clip" />@endif {{ $this->when($row['received_at']) }}</span>
                            </div>
                            <div><span class="wt-about">{{ $row['subject'] ?: '(no subject)' }}</span></div>
                            @if (isset($tickets[$row['id']]) || isset($companies[$address]))
                                <span class="wt-tags">
                                    @isset ($tickets[$row['id']]) <x-filament::badge size="sm">{{ $tickets[$row['id']]->number }}</x-filament::badge> @endisset
                                    @isset ($companies[$address]) <x-filament::badge size="sm" color="gray">{{ $companies[$address] }}</x-filament::badge> @endisset
                                </span>
                            @endif
                        </button>
                    @endforeach
                    @if ($threads['has_more'])
                        <div style="padding:1rem;text-align:center"><x-filament::button color="gray" size="sm" wire:click="more">Show older</x-filament::button></div>
                    @elseif (! $threads['data'] && ! $threads['problem'])
                        <div class="wt-none">{{ $search === '' ? 'No emails here.' : 'No emails match that.' }}</div>
                    @endif
                </div>
            </section>

            <section class="wt-open" aria-label="Email">
                @if (! $thread)
                    <div class="wt-none" style="margin:auto"><x-filament::icon icon="heroicon-o-envelope-open" />Pick an email to read it.</div>
                @elseif (! is_array($emails))
                    <div class="wt-none" style="margin:auto" role="alert">{{ $emails }}<br><x-filament::link tag="button" wire:click="close">Back</x-filament::link></div>
                @else
                    <div class="wt-top">
                        <x-filament::icon-button class="wt-back" icon="heroicon-m-arrow-left" color="gray" wire:click="close" label="Back" />
                        <h2>{{ $subject }}</h2>
                        @if ($folder === 'inbox' || $folder === 'sent')
                            <x-filament::icon-button icon="heroicon-o-archive-box" color="gray" wire:click="move('archive')" label="Archive" tooltip="Archive" />
                            <x-filament::icon-button icon="heroicon-o-envelope" color="gray" wire:click="markUnread" label="Mark unread" tooltip="Mark unread" />
                            <x-filament::icon-button icon="heroicon-o-no-symbol" color="gray" wire:click="move('spam')" label="Spam" tooltip="Spam" />
                        @else
                            <x-filament::icon-button icon="heroicon-o-inbox-arrow-down" color="gray" wire:click="move('inbox')" label="Move to inbox" tooltip="Move to inbox" />
                        @endif
                        @if ($folder !== 'trash')
                            <x-filament::icon-button icon="heroicon-o-trash" color="gray" wire:click="move('trash')" label="Trash" tooltip="Trash" />
                        @endif
                    </div>

                    <div @class(['wt-sort', 'wt-waits' => $toSort])>
                        @if ($ticket && ! $toSort)
                            <span>On ticket <x-filament::link :href="TicketResource::getUrl('view', ['record' => $ticket])">{{ $ticket->number }}</x-filament::link> · {{ $ticket->telco->name }} · {{ $ticket->status->getLabel() }}</span>
                        @else
                            <span>{{ $toSort ? "Not on a ticket yet. {$toSort->reason}." : 'Not on a ticket.' }}</span>
                            @if ($about && $about['direction'] === 'inbound')
                                <x-filament::button size="sm" icon="heroicon-m-ticket" wire:click="mountAction('ticket')">Open a ticket</x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('existing')">Add to a ticket</x-filament::button>
                            @endif
                            @if ($toSort)
                                <x-filament::button size="sm" color="gray" wire:click="ignore">No ticket needed</x-filament::button>
                            @endif
                        @endif
                    </div>

                    <div class="wt-letters" wire:key="letters-{{ $thread }}" x-data x-init="$nextTick(() => $el.lastElementChild?.scrollIntoView({ block: 'start' }))" tabindex="0">
                        @foreach ($emails as $email)
                            @php([$name, $address] = ResendInbox::person($email['from']))
                            <article wire:key="e{{ $email['id'] }}" @class(['wt-letter', 'wt-mine' => $email['direction'] === 'outbound'])>
                                <header>
                                    <span class="wt-initials" aria-hidden="true">@isset ($faces[$address])<img src="{{ $faces[$address] }}" alt="">@else{{ str($name)->explode(' ')->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->take(2)->implode('') }}@endisset</span>
                                    <div>
                                        <strong>{{ $name }}</strong> @if ($name !== $address)<span style="opacity:.7">{{ $address }}</span>@endif
                                        <small>To {{ implode(', ', [...$email['to'], ...$email['cc']]) }} · {{ Carbon::parse($email['received_at'])->timezone($timezone)->format('M j, Y, g:i A') }}</small>
                                    </div>
                                    <x-filament::icon-button icon="heroicon-o-arrow-uturn-right" color="gray" size="sm" wire:click="mountAction('forward', { email: '{{ $email['id'] }}' })" label="Forward" tooltip="Forward" />
                                </header>
                                @if (filled($email['html']))
                                    @php($hasPictures = ! in_array($email['id'], $this->pictures, true) && preg_match('/<img[^>]+src\s*=\s*["\']?\s*https?:/i', $email['html']))
                                    @if ($hasPictures)
                                        <div class="wt-sort"><span>Pictures are hidden, because they can tell the sender that you opened this.</span><x-filament::link tag="button" size="sm" wire:click="showPictures('{{ $email['id'] }}')">Show pictures</x-filament::link></div>
                                    @endif
                                    <div class="wt-html" wire:ignore wire:key="h{{ $email['id'] }}{{ in_array($email['id'], $this->pictures, true) ? 'p' : '' }}">
                                        <iframe title="Email from {{ $name }}" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" srcdoc="{{ $this->page($email) }}"
                                            x-data="{ fit() { const page = $el.contentDocument?.documentElement; if (page) { $el.style.height = 0; $el.style.height = page.scrollHeight + 'px' } } }" x-init="fit()" x-on:load="fit()" x-on:resize.window.debounce="fit()"></iframe>
                                    </div>
                                @else
                                    <div class="wt-text">{{ trim((string) $email['text']) ?: '(no text)' }}</div>
                                @endif
                                @if ($email['attachments'])
                                    <footer>
                                        <div class="wt-files">
                                            @foreach ($email['attachments'] as $file)
                                                @php($ending = strtolower(pathinfo((string) $file['filename'], PATHINFO_EXTENSION)))
                                                @php($kind = match (true) { in_array($ending, ['png', 'jpg', 'jpeg', 'gif', 'webp']) => 'image', $ending === 'pdf' => 'pdf', $ending === 'mp4' => 'video', in_array($ending, ['txt', 'log', 'rsc', 'cfg', 'conf', 'ini', 'csv']) => 'text', default => null })
                                                <a class="wt-file" href="{{ route('inbox.file', [$email['id'], $file['id']]) }}" target="_blank" rel="noopener" @if ($kind) data-preview="{{ $kind }}" data-name="{{ $file['filename'] }}" @endif><x-filament::icon icon="heroicon-m-paper-clip" class="wt-clip" /> {{ $file['filename'] ?: 'File' }} @if ($file['size'])<span class="wt-small">{{ Number::fileSize($file['size']) }}</span>@endif</a>
                                            @endforeach
                                        </div>
                                    </footer>
                                @endif
                            </article>
                        @endforeach
                    </div>

                    <form class="wt-answer" wire:submit="reply" wire:key="answer-{{ $thread }}" x-data="{ busy: false }" x-on:form-processing-started="busy = true" x-on:form-processing-finished="busy = false">
                        <div class="wt-fields" style="position:relative">{{ $this->form }}</div>
                        <div class="wt-send">
                            <span class="wt-hint">To {{ $recipients }}{{ $ticket ? ", and added to {$ticket->number}" : '' }}</span>
                            <x-filament::icon-button type="button" icon="heroicon-o-paper-clip" color="gray" size="lg" label="Add files" tooltip="Add files" x-on:click="$root.querySelector('.filepond--browser')?.click()" />
                            @if ($canImprove)
                                <x-filament::link tag="button" type="button" color="gray" size="sm" icon="heroicon-m-arrow-uturn-left" x-cloak x-show="$store.improved.can($wire, 'data.body')" x-on:click="$store.improved.undo($wire, 'data.body')">Undo</x-filament::link>
                                <x-filament::icon-button type="button" icon="heroicon-o-sparkles" color="gray" size="lg" wire:click="mountAction('improve')" label="Improve with AI" tooltip="Improve with AI" />
                            @endif
                            @if ($replies->isNotEmpty())
                                <x-filament::dropdown placement="top-end" width="sm" max-height="18rem">
                                    <x-slot name="trigger"><x-filament::icon-button type="button" icon="heroicon-o-chat-bubble-left-right" color="gray" size="lg" wire:target="insertReply" label="Saved replies" tooltip="Saved replies" /></x-slot>
                                    <x-filament::dropdown.list>
                                        @foreach ($replies as $id => $title)
                                            <x-filament::dropdown.list.item wire:target="insertReply" wire:key="r{{ $id }}" x-on:click="$wire.insertReply({{ $id }}); close()">{{ $title }}</x-filament::dropdown.list.item>
                                        @endforeach
                                    </x-filament::dropdown.list>
                                </x-filament::dropdown>
                            @endif
                            @if ($others)
                                <x-filament::button type="button" color="gray" wire:click="reply(true)" wire:target="reply" x-bind:disabled="busy" tooltip="Also {{ implode(', ', $others) }}">Reply to all</x-filament::button>
                            @endif
                            <x-filament::button type="submit" icon="heroicon-m-paper-airplane" wire:target="reply" x-bind:disabled="busy">Reply</x-filament::button>
                        </div>
                    </form>
                @endif
            </section>
        </div>
    @endif
</x-filament-panels::page>
