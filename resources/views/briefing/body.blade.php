{{-- One person's morning briefing. Plain styles, so it reads the same in the app and in email. $briefing: what Briefing::for() gives. --}}
@php($facts = $briefing['facts'])
@php($ticketUrl = fn (array $t) => \App\Filament\Admin\Resources\TicketResource::getUrl('view', ['record' => $t['_id']], panel: 'admin'))
@php($h = 'margin:22px 0 8px;font-size:15px;font-weight:700')
@php($muted = 'opacity:.7')
@php($list = 'margin:0;padding-left:20px;line-height:1.55;list-style:disc')
@php($ticketLine = function (array $t) use ($ticketUrl) {
    return '<a href="'.e($ticketUrl($t)).'" style="color:#0f766e;font-weight:600;text-decoration:none">'.e($t['ticket']).'</a> '
        .e($t['company'] ?? '').' · '.e($t['subject'] ?? '')
        .' <span style="opacity:.7">('.e($t['severity']).', '.e($t['status']).($t['due'] ? ($t['late'] ? ', <span style="color:#dc2626">late since '.e($t['due']).'</span>' : ', due '.e($t['due'])) : '').')</span>';
})

@if ($briefing['by_ai'])
    <div style="font-size:16px;font-weight:600;line-height:1.45">{{ $briefing['headline'] }}</div>
    <div style="margin-top:6px;line-height:1.6">{{ $briefing['summary'] }}</div>
    @if ($briefing['todo'])
        <div style="{{ $h }}">To do today</div>
        <ol style="{{ $list }};list-style:decimal">@foreach ($briefing['todo'] as $item)<li>{{ $item }}</li>@endforeach</ol>
    @endif
    @if ($briefing['watch'])
        <div style="{{ $h }}">Keep an eye on</div>
        <ul style="{{ $list }}">@foreach ($briefing['watch'] as $item)<li>{{ $item }}</li>@endforeach</ul>
    @endif
    <div style="margin-top:8px;font-size:12px;{{ $muted }}">Written by AI from the facts below. Check before acting on it.</div>
    <hr style="border:0;border-top:1px solid rgb(128 128 128 / .3);margin:20px 0 4px">
@elseif ($briefing['ai_error'])
    <div style="font-size:13px;{{ $muted }}">The AI summary is missing today: {{ $briefing['ai_error'] }}</div>
@endif

<div style="{{ $h }}">Your tickets</div>
@if ($facts['mine']['on_call_today'])<div style="margin-bottom:6px">📟 You are on call today.</div>@endif
@if ($facts['mine']['open_tickets'])
    <ul style="{{ $list }}">@foreach ($facts['mine']['open_tickets'] as $t)<li>{!! $ticketLine($t) !!}</li>@endforeach</ul>
    @if ($facts['mine']['more_open_tickets'])<div style="{{ $muted }}">And {{ $facts['mine']['more_open_tickets'] }} more.</div>@endif
@else
    <div style="{{ $muted }}">None open. Nice.</div>
@endif

<div style="{{ $h }}">Tickets for everyone</div>
<div>{{ $facts['tickets']['open'] }} open · {{ $facts['tickets']['opened_since'] }} new and {{ $facts['tickets']['resolved_since'] }} resolved since {{ $facts['since'] }}</div>
@if ($facts['tickets']['late'])
    <div style="margin-top:8px;font-weight:600;color:#dc2626">Late ({{ $facts['tickets']['late_count'] }})</div>
    <ul style="{{ $list }}">@foreach ($facts['tickets']['late'] as $t)<li>{!! $ticketLine($t) !!}</li>@endforeach</ul>
@endif
@if ($facts['tickets']['unassigned'])
    <div style="margin-top:8px;font-weight:600">Nobody assigned ({{ $facts['tickets']['unassigned_count'] }})</div>
    <ul style="{{ $list }}">@foreach ($facts['tickets']['unassigned'] as $t)<li>{!! $ticketLine($t) !!}</li>@endforeach</ul>
@endif

@php($net = $facts['network'])
<div style="{{ $h }}">Networks</div>
<div>
    {{ $net['devices_down_count'] ? $net['devices_down_count'].' '.str('device')->plural($net['devices_down_count']).' down' : 'All devices up' }}
    · {{ $net['open_alerts_count'] }} open {{ str('alert')->plural($net['open_alerts_count']) }}
    · {{ $net['alerts_raised_since'] }} raised and {{ $net['alerts_cleared_since'] }} cleared since {{ $facts['since'] }}
</div>
@if ($net['monitoring_not_working'])
    <div style="margin-top:8px;font-weight:600;color:#d97706">Monitoring not working</div>
    <ul style="{{ $list }}">@foreach ($net['monitoring_not_working'] as $line)<li>{{ $line }}</li>@endforeach</ul>
@endif
@if ($net['devices_down'])
    <div style="margin-top:8px;font-weight:600">Down now</div>
    <ul style="{{ $list }}">@foreach ($net['devices_down'] as $d)<li>{{ $d['device'] }} <span style="{{ $muted }}">{{ $d['company'] }}</span></li>@endforeach</ul>
@endif
@if ($net['open_alerts'])
    <div style="margin-top:8px;font-weight:600">Open alerts</div>
    <ul style="{{ $list }}">@foreach ($net['open_alerts'] as $a)<li>{{ $a['alert'] }} on {{ $a['device'] ?? 'a device' }} <span style="{{ $muted }}">{{ $a['company'] }}, since {{ $a['since'] }}{{ $a['ticket'] ? ', ticket '.$a['ticket'] : '' }}</span></li>@endforeach</ul>
@endif
@if ($net['new_devices_since'] || $net['removed_devices_since'])
    <div style="margin-top:8px;font-weight:600">Device changes since {{ $facts['since'] }}</div>
    <ul style="{{ $list }}">
        @foreach ($net['new_devices_since'] as $d)<li>New: {{ $d }}</li>@endforeach
        @foreach ($net['removed_devices_since'] as $d)<li>Removed: {{ $d }}</li>@endforeach
    </ul>
@endif
@if ($net['ai_device_checks'])
    <div style="margin-top:8px;font-weight:600">From the daily device check</div>
    <ul style="{{ $list }}">@foreach ($net['ai_device_checks'] as $c)<li><strong>{{ $c['company'] }}</strong>: {{ $c['summary'] }} <span style="{{ $muted }}">({{ $c['devices_flagged'] }} flagged)</span></li>@endforeach</ul>
@endif

@php($plan = $facts['today_planned'])
@if ($plan['outages_open'] || $plan['maintenance'] || $plan['changes'])
    <div style="{{ $h }}">Today</div>
    <ul style="{{ $list }}">
        @foreach ($plan['outages_open'] as $o)<li>Outage still open: {{ $o }}</li>@endforeach
        @foreach ($plan['maintenance'] as $m)<li>Maintenance: {{ $m }}</li>@endforeach
        @foreach ($plan['changes'] as $c)<li>Change: {{ $c }}</li>@endforeach
    </ul>
@endif

@isset($facts['billing'])
    @php($bill = $facts['billing'])
    @if ($bill['overdue'] || $bill['due_this_week'] || $bill['proof_to_check'])
        <div style="{{ $h }}">Billing</div>
        <ul style="{{ $list }}">
            @foreach ($bill['overdue'] as $line)<li style="color:#dc2626">Overdue: {{ $line }}</li>@endforeach
            @foreach ($bill['due_this_week'] as $line)<li>Due this week: {{ $line }}</li>@endforeach
            @if ($bill['proof_to_check'])<li>{{ $bill['proof_to_check'] }} proof of payment to check</li>@endif
        </ul>
    @endif
@endisset
