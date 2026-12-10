Good morning, {{ $name }} ({{ $briefing['facts']['today'] }})

@if ($briefing['by_ai'])
{!! $briefing['headline'] !!}

{!! $briefing['summary'] !!}

@if ($briefing['todo'])
To do today:
@foreach ($briefing['todo'] as $item)
- {!! $item !!}
@endforeach

@endif
@if ($briefing['watch'])
Keep an eye on:
@foreach ($briefing['watch'] as $item)
- {!! $item !!}
@endforeach

@endif
@endif
Your tickets:
@forelse ($briefing['facts']['mine']['open_tickets'] as $t)
- {!! $t['ticket'] !!} {!! $t['company'] !!}: {!! $t['subject'] !!} ({{ $t['severity'] }}, {{ $t['status'] }}{{ $t['late'] ? ', late' : '' }})
@empty
- None open.
@endforelse

Late tickets: {{ $briefing['facts']['tickets']['late_count'] }} · Nobody assigned: {{ $briefing['facts']['tickets']['unassigned_count'] }}
Devices down: {{ $briefing['facts']['network']['devices_down_count'] }} · Open alerts: {{ $briefing['facts']['network']['open_alerts_count'] }}

The full briefing: {!! $url !!}
