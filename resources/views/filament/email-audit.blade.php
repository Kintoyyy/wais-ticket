<x-filament-panels::page>
    @php
        $hasKey = \App\Services\Mail\ResendInbox::hasKey();
        $counts = $this->counts();
        $threads = $this->threads();
        $totalFilteredEmails = array_sum(array_column($threads, 'count'));
        $activeThread = $this->selectedThread();
        $allExpanded = $activeThread !== null && count($expandedIds) >= count($activeThread['messages']);
    @endphp

    <style>
        .ea-thread-row { border-bottom: 1px solid rgb(128 128 128 / .15); cursor: pointer; transition: background-color .15s ease; }
        .ea-thread-row:hover { background: rgb(128 128 128 / .07); }
        .ea-thread-row.ea-active { background: rgb(15 118 110 / .12); }
        .ea-count { display: inline-flex; align-items: center; justify-content: center; min-width: 1.35rem; height: 1.35rem; padding: 0 .4rem; border-radius: 999px; font-size: .72rem; font-weight: 700; background: rgb(15 118 110 / .16); color: #0f766e; vertical-align: middle; margin-left: .4rem; }
        .dark .ea-count { background: rgb(45 212 191 / .18); color: #5eead4; }
        .ea-stack { display: flex; flex-direction: column; gap: .625rem; }
        .ea-card { border: 1px solid rgb(128 128 128 / .25); border-radius: .75rem; overflow: hidden; background: rgb(128 128 128 / .03); }
        .ea-card.ea-card-open { border-color: rgb(15 118 110 / .45); }
        .ea-card-head { width: 100%; display: flex; align-items: center; justify-content: space-between; gap: .75rem; padding: .75rem 1rem; text-align: left; cursor: pointer; background: transparent; border: 0; color: inherit; }
        .ea-card-head:hover { background: rgb(128 128 128 / .06); }
        .ea-card-body { padding: 0 1rem 1rem; border-top: 1px solid rgb(128 128 128 / .18); }
        .ea-chevron { width: 1rem; height: 1rem; opacity: .65; transition: transform .15s ease; flex-shrink: 0; }
        .ea-card-open .ea-chevron { transform: rotate(180deg); }
    </style>

    @if (! $hasKey)
        <x-filament::section>
            <div style="font-size:.95rem">
                Add your Resend API key under <strong>Settings → Email</strong> to inspect outbound emails sent to clients and staff.
            </div>
        </x-filament::section>
    @else
        @if ($error)
            <x-filament::section>
                <div style="color:var(--danger-500, #ef4444);font-size:.9rem">{{ $error }}</div>
            </x-filament::section>
        @endif

        @if ($selectedError && ! $activeThread)
            <x-filament::section>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem">
                    <div style="color:var(--danger-500, #ef4444);font-size:.9rem">{{ $selectedError }}</div>
                    <x-filament::button size="xs" color="gray" wire:click="closeInspector">Close</x-filament::button>
                </div>
            </x-filament::section>
        @endif

        @if ($activeThread)
            <x-filament::section>
                <div style="display:flex;justify-content:space-between;align-items:start;gap:1rem;flex-wrap:wrap;margin-bottom:1rem">
                    <div style="min-width:0;flex:1">
                        <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin-bottom:.25rem">
                            <x-filament::badge :color="$activeThread['status_color']">{{ $activeThread['status_label'] }}</x-filament::badge>
                            <x-filament::badge color="gray">{{ $activeThread['count'] }} {{ \Illuminate\Support\Str::plural('email', $activeThread['count']) }}</x-filament::badge>
                            @if ($activeThread['company'])
                                <span style="font-size:.825rem;opacity:.75">{{ $activeThread['company'] }}</span>
                            @endif
                        </div>
                        <h3 style="margin:0;font-size:1.05rem;font-weight:700;overflow-wrap:anywhere">{{ $activeThread['subject'] }}</h3>
                        <div style="font-size:.825rem;opacity:.75;margin-top:.25rem;overflow-wrap:anywhere">
                            <strong>Participants:</strong> {{ implode(', ', $activeThread['recipients']) }}
                        </div>
                    </div>
                    <div style="display:flex;gap:.5rem;flex-wrap:wrap;flex-shrink:0">
                        @if ($activeThread['ticket_url'])
                            <x-filament::button size="xs" color="primary" tag="a" :href="$activeThread['ticket_url']" icon="heroicon-m-ticket">Open ticket</x-filament::button>
                        @endif
                        @if ($activeThread['count'] > 1)
                            @if ($allExpanded)
                                <x-filament::button size="xs" color="gray" wire:click="collapseThread">Collapse</x-filament::button>
                            @else
                                <x-filament::button size="xs" color="gray" wire:click="expandAllInThread">Expand all ({{ $activeThread['count'] }})</x-filament::button>
                            @endif
                        @endif
                        <x-filament::button size="xs" color="gray" wire:click="closeInspector">Close</x-filament::button>
                    </div>
                </div>

                <div class="ea-stack">
                    @foreach ($activeThread['messages'] as $index => $msg)
                        @php
                            $isExpanded = in_array($msg['id'], $expandedIds, true);
                            $detail = $loadedEmails[$msg['id']] ?? null;
                            $msgError = $emailErrors[$msg['id']] ?? null;
                        @endphp
                        <div wire:key="thread-msg-{{ $msg['id'] }}" @class(['ea-card', 'ea-card-open' => $isExpanded])>
                            <button type="button" class="ea-card-head" wire:click="toggleEmail('{{ $msg['id'] }}')">
                                <div style="display:flex;align-items:center;gap:.5rem;min-width:0;flex-wrap:wrap">
                                    <span style="font-size:.75rem;font-weight:600;opacity:.55">#{{ $index + 1 }}</span>
                                    <x-filament::badge size="sm" :color="$msg['status_color']">{{ $msg['status_label'] }}</x-filament::badge>
                                    <x-filament::badge size="sm" :color="$msg['audience'] === 'client' ? 'info' : ($msg['audience'] === 'staff' ? 'gray' : 'warning')">
                                        {{ $msg['audience'] === 'client' ? 'Client' : ($msg['audience'] === 'staff' ? 'Staff' : 'Other') }}
                                    </x-filament::badge>
                                    <span style="font-size:.85rem;font-weight:600;overflow-wrap:anywhere">{{ $msg['to_display'] }}</span>
                                    @if ($msg['recipient_name'])
                                        <span style="font-size:.8rem;opacity:.65">({{ $msg['recipient_name'] }})</span>
                                    @endif
                                </div>
                                <div style="display:flex;align-items:center;gap:.5rem;flex-shrink:0">
                                    <span style="font-size:.8rem;opacity:.7;white-space:nowrap" title="{{ $msg['sent_exact'] }}">{{ $msg['sent_exact'] ?: $msg['sent_human'] }}</span>
                                    <x-filament::icon icon="heroicon-m-chevron-down" class="ea-chevron" />
                                </div>
                            </button>

                            @if ($isExpanded)
                                <div class="ea-card-body">
                                    @if ($msgError)
                                        <div style="color:var(--danger-500, #ef4444);font-size:.875rem;padding-top:.75rem">{{ $msgError }}</div>
                                    @elseif ($detail)
                                        <div style="display:flex;justify-content:space-between;align-items:start;gap:1rem;padding:.75rem 0;flex-wrap:wrap">
                                            <div style="font-size:.825rem;opacity:.8;display:grid;gap:.15rem;min-width:0">
                                                <div><strong>From:</strong> {{ $detail['from'] }}</div>
                                                <div><strong>To:</strong> {{ implode(', ', $detail['to']) }}</div>
                                                @if ($detail['cc'])
                                                    <div><strong>CC:</strong> {{ implode(', ', $detail['cc']) }}</div>
                                                @endif
                                            </div>
                                            <x-filament::button size="xs" color="gray" tag="a" :href="$detail['resend_url']" target="_blank" icon="heroicon-m-arrow-top-right-on-square" icon-position="after">Resend</x-filament::button>
                                        </div>

                                        @if ($detail['html'])
                                            <iframe
                                                sandbox=""
                                                srcdoc="{{ $detail['html'] }}"
                                                style="width:100%;height:380px;border:1px solid rgb(128 128 128 / .25);border-radius:10px;background:#ffffff"
                                                title="Email preview"
                                            ></iframe>
                                        @elseif ($detail['text'])
                                            <pre style="white-space:pre-wrap;font-family:inherit;font-size:.875rem;line-height:1.55;margin:0;padding:1rem;border:1px solid rgb(128 128 128 / .25);border-radius:10px">{{ $detail['text'] }}</pre>
                                        @else
                                            <div style="font-size:.875rem;opacity:.7">No body returned by Resend for this email.</div>
                                        @endif
                                    @else
                                        <div style="font-size:.85rem;opacity:.7;padding-top:.75rem">Loading email…</div>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif

        <x-filament::section>
            <div style="display:flex;flex-wrap:wrap;gap:.75rem;justify-content:space-between;align-items:center;margin-bottom:1rem">
                <div style="display:flex;flex-wrap:wrap;gap:.375rem;align-items:center">
                    @foreach (['all' => 'All', 'client' => 'Clients', 'staff' => 'Staff', 'other' => 'Other'] as $key => $label)
                        <x-filament::button
                            size="sm"
                            :color="$audience === $key ? 'primary' : 'gray'"
                            wire:click="$set('audience', '{{ $key }}')"
                        >
                            {{ $label }} ({{ $counts[$key] }})
                        </x-filament::button>
                    @endforeach
                    <span style="font-size:.8rem;opacity:.65;margin-left:.25rem">
                        {{ count($threads) }} {{ \Illuminate\Support\Str::plural('thread', count($threads)) }} · {{ $totalFilteredEmails }} {{ \Illuminate\Support\Str::plural('email', $totalFilteredEmails) }}
                    </span>
                </div>

                <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center">
                    <x-filament::input.wrapper style="min-width:220px">
                        <x-filament::input
                            type="search"
                            wire:model.live.debounce.250ms="search"
                            placeholder="Search recipient, company, subject..."
                        />
                    </x-filament::input.wrapper>

                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="status">
                            <option value="">All statuses</option>
                            <option value="delivered">Delivered</option>
                            <option value="sent">Sent</option>
                            <option value="delivery_delayed">Delayed</option>
                            <option value="bounced">Bounced</option>
                            <option value="complained">Complained</option>
                            <option value="failed">Failed</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>
            </div>

            @if ($threads === [])
                <div style="padding:2rem 0;text-align:center;font-size:.9rem;opacity:.7">
                    No matching email threads on this page.
                </div>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                        <thead>
                            <tr style="border-bottom:1px solid rgb(128 128 128 / .25);text-align:left;opacity:.7;font-size:.78rem;text-transform:uppercase;letter-spacing:.03em">
                                <th style="padding:.5rem .75rem .5rem 0">Participants</th>
                                <th style="padding:.5rem .75rem">Type</th>
                                <th style="padding:.5rem .75rem">Status</th>
                                <th style="padding:.5rem .75rem">Thread</th>
                                <th style="padding:.5rem 0 .5rem .75rem;text-align:right">Latest</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($threads as $thread)
                                <tr
                                    wire:key="resend-thread-{{ md5($thread['key']) }}"
                                    wire:click="openThread('{{ $thread['key'] }}')"
                                    @class(['ea-thread-row', 'ea-active' => $selectedThreadKey === $thread['key']])
                                >
                                    <td style="padding:.65rem .75rem .65rem 0;white-space:nowrap">
                                        <div style="font-weight:500">
                                            {{ $thread['recipients'][0] ?? '' }}
                                            @if (count($thread['recipients']) > 1)
                                                <span style="font-size:.75rem;opacity:.65">+{{ count($thread['recipients']) - 1 }} more</span>
                                            @endif
                                        </div>
                                        @if ($thread['company'])
                                            <div style="font-size:.78rem;opacity:.7">{{ $thread['company'] }}@if ($thread['recipient_name']) · {{ $thread['recipient_name'] }}@endif</div>
                                        @elseif ($thread['recipient_name'])
                                            <div style="font-size:.78rem;opacity:.7">{{ $thread['recipient_name'] }}</div>
                                        @endif
                                    </td>
                                    <td style="padding:.65rem .75rem;white-space:nowrap">
                                        <div style="display:flex;gap:.25rem;flex-wrap:wrap">
                                            @foreach ($thread['audiences'] as $aud)
                                                <x-filament::badge :color="$aud === 'client' ? 'info' : ($aud === 'staff' ? 'gray' : 'warning')">
                                                    {{ $aud === 'client' ? 'Client' : ($aud === 'staff' ? 'Staff' : 'Other') }}
                                                </x-filament::badge>
                                            @endforeach
                                        </div>
                                    </td>
                                    <td style="padding:.65rem .75rem;white-space:nowrap">
                                        <x-filament::badge :color="$thread['status_color']">{{ $thread['status_label'] }}</x-filament::badge>
                                    </td>
                                    <td style="padding:.65rem .75rem;max-width:440px;overflow-wrap:anywhere">
                                        <span>{{ $thread['subject'] }}</span>
                                        @if ($thread['count'] > 1)
                                            <span class="ea-count" title="{{ $thread['count'] }} emails in this thread">{{ $thread['count'] }}</span>
                                        @endif
                                    </td>
                                    <td style="padding:.65rem 0 .65rem .75rem;text-align:right;white-space:nowrap;opacity:.75" title="{{ $thread['sent_exact'] }}">
                                        {{ $thread['sent_human'] }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($history !== [] || $hasMore)
                <div style="display:flex;justify-content:flex-end;gap:.5rem;margin-top:1rem">
                    <x-filament::button size="sm" color="gray" wire:click="previousPage" :disabled="$history === []">Newer</x-filament::button>
                    <x-filament::button size="sm" color="gray" wire:click="nextPage" :disabled="! $hasMore">Older</x-filament::button>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
