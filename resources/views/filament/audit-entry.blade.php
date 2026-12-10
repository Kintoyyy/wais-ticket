@php($show = fn ($value) => is_array($value) ? json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value))
<div style="display:grid;gap:1rem;font-size:.875rem">
    <div style="display:grid;grid-template-columns:max-content 1fr;gap:.25rem 1rem">
        <span style="opacity:.7">When</span><span>{{ $entry->created_at->timezone(config('app.display_timezone'))->format('M j, Y, g:i:s A') }}</span>
        <span style="opacity:.7">Who</span><span>{{ $entry->user_name ?? 'The system' }}</span>
        @if ($entry->telco)<span style="opacity:.7">Company</span><span>{{ $entry->telco->name }}</span>@endif
        @if ($entry->subject_type)<span style="opacity:.7">Record</span><span>{{ $entry->kind() }} #{{ $entry->subject_id }}</span>@endif
        @if ($entry->note)<span style="opacity:.7">Note</span><span>{{ $entry->note }}</span>@endif
        @if ($entry->ip)<span style="opacity:.7">From</span><span>{{ $entry->ip }}</span>@endif
        @if ($entry->user_agent)<span style="opacity:.7">Browser</span><span style="overflow-wrap:anywhere;opacity:.8">{{ $entry->user_agent }}</span>@endif
        @if ($entry->url)<span style="opacity:.7">Page</span><span style="overflow-wrap:anywhere">{{ $entry->url }}</span>@endif
    </div>
    @if ($entry->changes)
        <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse">
                <thead><tr style="text-align:left;opacity:.7">
                    <th style="padding:.375rem .5rem">Field</th>
                    @if ($entry->action === 'updated')<th style="padding:.375rem .5rem">Before</th><th style="padding:.375rem .5rem">After</th>@else<th style="padding:.375rem .5rem">Value</th>@endif
                </tr></thead>
                <tbody>
                    @foreach ($entry->changes as $field => $value)
                        <tr style="border-top:1px solid rgb(128 128 128 / .2);vertical-align:top">
                            <td style="padding:.375rem .5rem;white-space:nowrap">{{ str_replace('_', ' ', $field) }}</td>
                            @if ($entry->action === 'updated' && is_array($value) && array_key_exists('old', $value))
                                <td style="padding:.375rem .5rem;white-space:pre-wrap;overflow-wrap:anywhere;color:#dc2626">{{ $show($value['old']) }}</td>
                                <td style="padding:.375rem .5rem;white-space:pre-wrap;overflow-wrap:anywhere;color:#16a34a">{{ $show($value['new']) }}</td>
                            @else
                                <td style="padding:.375rem .5rem;white-space:pre-wrap;overflow-wrap:anywhere">{{ $show($value) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
