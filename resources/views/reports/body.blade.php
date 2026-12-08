{{-- Shared by the screen and the PDF, so it sticks to tables and plain styles. --}}
@php($d = $report->data)
@php($time = fn (?int $m) => \App\Services\Reports\MonthlyReports::duration($m))
@php($percent = fn (?int $p) => $p === null ? 'None yet' : $p.'%')
@if (filled($report->summary))
    <h2 style="font-size:15px;margin:18px 0 6px">Summary</h2>
    <div style="line-height:1.5">{!! nl2br(e($report->summary)) !!}</div>
@endif
<h2 style="font-size:15px;margin:18px 0 6px">At a glance</h2>
<table style="width:100%;border-collapse:collapse;font-size:13px">
    @foreach (array_filter([
        'Tickets opened' => $d['opened'],
        'Tickets fixed' => $d['resolved'],
        'Still open' => $d['still_open'],
        'Usual time to first reply' => $time($d['response_minutes']),
        'Usual time to fix' => $time($d['resolve_minutes']),
        'First replies on time' => $percent($d['response_on_time']),
        'Fixes on time' => $percent($d['resolve_on_time']),
        'Planned changes approved' => $d['changes'],
        'Your rating of our help' => $d['rating'] === null ? 'None yet' : "{$d['rating']} of 5, from {$d['ratings']} ".str('ticket')->plural($d['ratings']),
        'Time spent' => $report->show_time ? $time($d['minutes']) : null,
    ], fn ($v) => $v !== null) as $label => $value)
        <tr><td style="padding:6px 0;border-bottom:1px solid #d4d4d8">{{ $label }}</td><td style="padding:6px 0;border-bottom:1px solid #d4d4d8;text-align:right;font-weight:bold">{{ $value }}</td></tr>
    @endforeach
</table>
@foreach (['How serious they were' => array_filter($d['severities']), 'What they were about' => $d['issues'], 'Devices with more than one ticket' => $d['devices']] as $title => $rows)
    @if ($rows)
        <h2 style="font-size:15px;margin:18px 0 6px">{{ $title }}</h2>
        <table style="width:100%;border-collapse:collapse;font-size:13px">
            @foreach ($rows as $label => $n)
                <tr><td style="padding:5px 0;border-bottom:1px solid #d4d4d8">{{ $label }}</td><td style="padding:5px 0;border-bottom:1px solid #d4d4d8;text-align:right;font-weight:bold">{{ $n }}</td></tr>
            @endforeach
        </table>
    @endif
@endforeach
@if ($d['urgent'])
    <h2 style="font-size:15px;margin:18px 0 6px">Outages</h2>
    <table style="width:100%;border-collapse:collapse;font-size:13px">
        @foreach ($d['urgent'] as $u)
            <tr>
                <td style="padding:5px 8px 5px 0;border-bottom:1px solid #d4d4d8;white-space:nowrap">{{ \Illuminate\Support\Carbon::parse($u['opened'])->timezone(config('app.display_timezone'))->format('M j, g:i A') }}</td>
                <td style="padding:5px 8px 5px 0;border-bottom:1px solid #d4d4d8">{{ $u['subject'] }} ({{ $u['number'] }})</td>
                <td style="padding:5px 0;border-bottom:1px solid #d4d4d8;text-align:right;white-space:nowrap">{{ $u['minutes'] === null ? 'Still open' : 'Fixed in '.$time($u['minutes']) }}</td>
            </tr>
        @endforeach
    </table>
@endif
