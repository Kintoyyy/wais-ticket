<x-filament-panels::page>
    @php
        $hasKey = \App\Services\Mail\ResendInbox::hasKey();
        $counts = $this->counts();
        $filtered = $this->filteredRows();
    @endphp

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

        @if ($selectedError)
            <x-filament::section>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:1rem">
                    <div style="color:var(--danger-500, #ef4444);font-size:.9rem">{{ $selectedError }}</div>
                    <x-filament::button size="xs" color="gray" wire:click="closeInspector">Close</x-filament::button>
                </div>
            </x-filament::section>
        @endif

        @if ($selected)
            <x-filament::section>
                <div style="display:flex;justify-content:space-between;align-items:start;gap:1rem;margin-bottom:1rem">
                    <div style="min-width:0">
                        <div style="display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin-bottom:.25rem">
                            <x-filament::badge :color="$selected['status_color']">{{ $selected['status_label'] }}</x-filament::badge>
                            <span style="font-size:.825rem;opacity:.7">{{ $selected['sent_at'] }}</span>
                        </div>
                        <h3 style="margin:0;font-size:1.05rem;font-weight:700;overflow-wrap:anywhere">{{ $selected['subject'] }}</h3>
                        <div style="font-size:.85rem;opacity:.8;margin-top:.35rem;display:grid;gap:.15rem">
                            <div><strong>From:</strong> {{ $selected['from'] }}</div>
                            <div><strong>To:</strong> {{ implode(', ', $selected['to']) }}</div>
                            @if ($selected['cc'])
                                <div><strong>CC:</strong> {{ implode(', ', $selected['cc']) }}</div>
                            @endif
                        </div>
                    </div>
                    <div style="display:flex;gap:.5rem;flex-shrink:0">
                        <x-filament::button size="xs" color="gray" tag="a" :href="$selected['resend_url']" target="_blank" icon="heroicon-m-arrow-top-right-on-square" icon-position="after">Resend</x-filament::button>
                        <x-filament::button size="xs" color="gray" wire:click="closeInspector">Close</x-filament::button>
                    </div>
                </div>

                @if ($selected['html'])
                    <iframe
                        sandbox=""
                        srcdoc="{{ $selected['html'] }}"
                        style="width:100%;height:460px;border:1px solid rgb(128 128 128 / .25);border-radius:10px;background:#ffffff"
                        title="Email preview"
                    ></iframe>
                @elseif ($selected['text'])
                    <pre style="white-space:pre-wrap;font-family:inherit;font-size:.875rem;line-height:1.55;margin:0;padding:1rem;border:1px solid rgb(128 128 128 / .25);border-radius:10px">{{ $selected['text'] }}</pre>
                @else
                    <div style="font-size:.875rem;opacity:.7">No body returned by Resend for this email.</div>
                @endif
            </x-filament::section>
        @endif

        <x-filament::section>
            <div style="display:flex;flex-wrap:wrap;gap:.75rem;justify-content:space-between;align-items:center;margin-bottom:1rem">
                <div style="display:flex;flex-wrap:wrap;gap:.375rem">
                    @foreach (['all' => 'All', 'client' => 'Clients', 'staff' => 'Staff', 'other' => 'Other'] as $key => $label)
                        <x-filament::button
                            size="sm"
                            :color="$audience === $key ? 'primary' : 'gray'"
                            wire:click="$set('audience', '{{ $key }}')"
                        >
                            {{ $label }} ({{ $counts[$key] }})
                        </x-filament::button>
                    @endforeach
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

            @if ($filtered === [])
                <div style="padding:2rem 0;text-align:center;font-size:.9rem;opacity:.7">
                    No matching emails on this page.
                </div>
            @else
                <div style="overflow-x:auto">
                    <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                        <thead>
                            <tr style="border-bottom:1px solid rgb(128 128 128 / .25);text-align:left;opacity:.7;font-size:.78rem;text-transform:uppercase;letter-spacing:.03em">
                                <th style="padding:.5rem .75rem .5rem 0">To</th>
                                <th style="padding:.5rem .75rem">Type</th>
                                <th style="padding:.5rem .75rem">Status</th>
                                <th style="padding:.5rem .75rem">Subject</th>
                                <th style="padding:.5rem 0 .5rem .75rem;text-align:right">Sent</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($filtered as $row)
                                <tr
                                    wire:key="resend-email-{{ $row['id'] }}"
                                    wire:click="inspect('{{ $row['id'] }}')"
                                    style="border-bottom:1px solid rgb(128 128 128 / .15);cursor:pointer"
                                >
                                    <td style="padding:.65rem .75rem .65rem 0;white-space:nowrap">
                                        <div style="font-weight:500">{{ $row['to_display'] }}</div>
                                        @if ($row['company'])
                                            <div style="font-size:.78rem;opacity:.7">{{ $row['company'] }}@if ($row['recipient_name']) · {{ $row['recipient_name'] }}@endif</div>
                                        @elseif ($row['recipient_name'])
                                            <div style="font-size:.78rem;opacity:.7">{{ $row['recipient_name'] }}</div>
                                        @endif
                                    </td>
                                    <td style="padding:.65rem .75rem;white-space:nowrap">
                                        <x-filament::badge :color="$row['audience'] === 'client' ? 'info' : ($row['audience'] === 'staff' ? 'gray' : 'warning')">
                                            {{ $row['audience'] === 'client' ? 'Client' : ($row['audience'] === 'staff' ? 'Staff' : 'Other') }}
                                        </x-filament::badge>
                                    </td>
                                    <td style="padding:.65rem .75rem;white-space:nowrap">
                                        <x-filament::badge :color="$row['status_color']">{{ $row['status_label'] }}</x-filament::badge>
                                    </td>
                                    <td style="padding:.65rem .75rem;max-width:420px;overflow-wrap:anywhere">
                                        {{ $row['subject'] }}
                                    </td>
                                    <td style="padding:.65rem 0 .65rem .75rem;text-align:right;white-space:nowrap;opacity:.75" title="{{ $row['sent_exact'] }}">
                                        {{ $row['sent_human'] }}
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
