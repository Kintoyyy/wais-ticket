@extends('reports.layout')
@php($d = $report->data)
@php($time = fn (?int $m) => \App\Services\Reports\MonthlyReports::duration($m))
@php($onTime = fn (?int $p) => $p === null ? null : "{$p}% on time")
@php($bars = array_filter(['How serious they were' => array_filter($d['severities']), 'What they were about' => $d['issues'], 'Devices with more than one ticket' => $d['devices']]))
@section('title', "{$report->telco->name} {$report->month->format('F Y')}")
@section('company', $report->telco->name)
@section('about', "Support report for {$report->month->format('F Y')}")
@section('footer', config('app.name')." · {$report->telco->name} · {$report->month->format('F Y')}")
@section('content')
    @include('reports.tiles', ['tiles' => [
        ['Tickets opened', $d['opened'], null, false],
        ['Tickets fixed', $d['resolved'], null, false],
        ['Still open', $d['still_open'], null, false],
        ['Your rating of our help', $d['rating'] === null ? 'None yet' : "{$d['rating']} of 5", $d['rating'] === null ? null : 'From '.$d['ratings'].' '.str('ticket')->plural($d['ratings']), false],
    ]])
    @include('reports.tiles', ['tiles' => array_values(array_filter([
        ['Usual time to first reply', $time($d['response_minutes']), $onTime($d['response_on_time']), false],
        ['Usual time to fix', $time($d['resolve_minutes']), $onTime($d['resolve_on_time']), false],
        ['Planned changes approved', $d['changes'], null, false],
        $report->show_time ? ['Time spent', $time($d['minutes']), null, false] : null,
    ]))])
    @if (filled($report->summary))
        <h2>Summary</h2>
        <div class="box">{!! nl2br(e($report->summary)) !!}</div>
    @endif
    @foreach ($bars as $title => $rows)
        <div class="together"><h2>{{ $title }}</h2>
        <table class="bars">
            @foreach ($rows as $label => $n)
                <tr>
                    <td style="width:38%;padding-right:12px">{{ $label }}</td>
                    <td style="width:54%"><div class="bar" style="width:{{ max(1, round($n / max($rows) * 100)) }}%"></div></td>
                    <td class="right" style="width:8%;font-weight:bold">{{ $n }}</td>
                </tr>
            @endforeach
        </table></div>
    @endforeach
    @if ($d['opened'] === 0)
        <p>There were no new tickets this month.</p>
    @endif
    @if ($d['urgent'])
        <h2>Outages</h2>
        <table class="list">
            <thead><tr><th style="width:20%">Started</th><th>What happened</th><th style="width:16%">Ticket</th><th class="right" style="width:20%">Result</th></tr></thead>
            <tbody>
                @foreach ($d['urgent'] as $u)
                    <tr>
                        <td class="nowrap">{{ \Illuminate\Support\Carbon::parse($u['opened'])->timezone(config('app.display_timezone'))->format('M j, g:i A') }}</td>
                        <td>{{ $u['subject'] }}</td>
                        <td class="nowrap">{{ $u['number'] }}</td>
                        <td class="right nowrap">@if ($u['minutes'] === null)<strong>Still open</strong>@else Fixed in {{ $time($u['minutes']) }}@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
@endsection
