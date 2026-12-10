{{-- The top of a bill or receipt: who it is from, what it is, and who it is for.
     $from: {name, lines}, $title, $meta: list of [label, value], $to: Telco, $side: optional html for the right of "Bill to". --}}
<table class="doc-head"><tr>
    <td style="width:55%">
        <img src="data:image/svg+xml;base64,{{ base64_encode(file_get_contents(public_path('icons/logo.svg'))) }}" alt="" style="width:30px;height:30px">
        <div class="from">
            <div class="who">{{ $from['name'] }}</div>
            @foreach ($from['lines'] as $line)<div style="white-space:pre-line">{{ $line }}</div>@endforeach
        </div>
    </td>
    <td>
        <div class="title" @if (mb_strlen($title) > 12) style="font-size:15px" @endif>{{ $title }}</div>
        <table class="meta" style="margin-top:6px">
            @foreach ($meta as [$label, $value])
                <tr><td class="label">{{ $label }}</td><td class="value" style="width:1%">{{ $value }}</td></tr>
            @endforeach
        </table>
    </td>
</tr></table>
<table class="parties"><tr>
    <td style="width:55%;padding-right:16px">
        <div class="caption">{{ $toLabel ?? 'Bill to' }}</div>
        <div style="font-weight:bold;font-size:12px">{{ $to->name }}</div>
        @if ($to->billing_address)<div style="white-space:pre-line">{{ $to->billing_address }}</div>@endif
        @if ($to->tin)<div>TIN {{ $to->tin }}</div>@endif
        @if ($to->billing_email)<div class="muted">{{ $to->billing_email }}</div>@endif
    </td>
    <td>{!! $side ?? '' !!}</td>
</tr></table>
