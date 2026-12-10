@extends('reports.layout')
@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
@php($paidSoFar = $bill->amount - $left)
@php($late = $left > 0 && $bill->due_on->lt($today))
@section('title', "{$bill->billNumber()} {$telco->name}")
@section('footer', "This is a bill, not a receipt. After you pay, send the proof in the portal under Billing, or reply to the email it came with. We email a receipt once it is confirmed.")
@section('header')
    @include('reports.billing-head', [
        'title' => 'BILL', 'to' => $telco,
        'meta' => array_values(array_filter([
            ['Bill number', $bill->billNumber()],
            ['Bill date', $issued->format('M j, Y')],
            $bill->period() ? ['Period', $bill->period()] : null,
            ['Due date', $bill->due_on->format('M j, Y')],
        ])),
        'side' => '<div class="due-box"><div class="caption">'.($left === 0 ? 'Paid in full' : 'Amount due').'</div><div class="big">'.e($pesos($left)).'</div><div class="muted">'
            .e($left === 0 ? 'Thank you.' : ($late ? 'Overdue since '.$bill->due_on->format('M j, Y') : 'Please pay by '.$bill->due_on->format('M j, Y'))).'</div></div>',
    ])
@endsection
@section('content')
    <table class="list">
        <thead><tr><th>Description</th><th class="right" style="width:24%">Amount</th></tr></thead>
        <tbody>
            <tr>
                <td>
                    <strong>{{ $bill->describe() }}</strong>
                    @if ($bill->project?->description)<div class="muted" style="white-space:pre-line;margin-top:2px">{{ $bill->project->description }}</div>@endif
                </td>
                <td class="right nowrap">{{ $pesos($bill->amount) }}</td>
            </tr>
        </tbody>
    </table>

    {{-- What has come in against it, then what is left. --}}
    <table class="sum" style="margin-top:6px">
        <tr><td style="width:52%"></td><td>Bill amount</td><td class="right nowrap" style="width:24%">{{ $pesos($bill->amount) }}</td></tr>
        @foreach ($applied as $part)
            <tr>
                <td></td>
                <td class="muted">Less {{ strtolower($part['credit']->type->getLabel()) }}, {{ $part['credit']->occurred_on->format('M j, Y') }}@if ($part['credit']->type->value === 'payment') · {{ $part['credit']->receiptNumber() }}@endif{{ $part['credit']->method ? ' · '.$part['credit']->method->getLabel() : '' }}{{ $part['credit']->reference ? ' · Ref. '.$part['credit']->reference : '' }}</td>
                <td class="right nowrap" style="color:#15803d">-{{ $pesos($part['amount']) }}</td>
            </tr>
        @endforeach
        <tr class="grand"><td style="background:none;border-top:0"></td><td>Amount due</td><td class="right nowrap">{{ $pesos($left) }}</td></tr>
    </table>

    @if ($others->isNotEmpty())
        <h2>Your other unpaid bills</h2>
        <table class="list together">
            <thead><tr><th style="width:15%">Bill</th><th>For</th><th style="width:16%">Due</th><th class="right" style="width:18%">Amount due</th></tr></thead>
            <tbody>
                @foreach ($others as $other)
                    @php($otherLate = $other->due_on->lt($today))
                    <tr>
                        <td class="nowrap">{{ $other->billNumber() }}</td>
                        <td>{{ $other->describe() }}</td>
                        <td class="nowrap">{{ $other->due_on->format('M j, Y') }}@if ($otherLate) <span class="stamp late">Overdue</span>@endif</td>
                        <td class="right nowrap">{{ $pesos($unpaid[$other->id]) }}</td>
                    </tr>
                @endforeach
                <tr class="total"><td colspan="3">Total you owe, this bill included</td><td class="right nowrap">{{ $pesos($balance) }}</td></tr>
            </tbody>
        </table>
    @endif

    @if ($stages)
        <h2>Payment schedule: {{ $bill->project->title }}</h2>
        <table class="list together">
            <thead><tr><th>Payment</th><th style="width:15%">Due</th><th class="right" style="width:16%">Amount</th><th class="right" style="width:16%">Paid</th><th class="right" style="width:16%">Balance</th><th style="width:12%">Status</th></tr></thead>
            <tbody>
                @foreach ($stages as $stage)
                    @php($stageLeft = $unpaid[$stage->id] ?? 0)
                    <tr @if ($stage->is($bill)) style="font-weight:bold;background:#f0fdfa" @endif>
                        <td>{{ $stage->note }}@if ($stage->is($bill)) <span class="muted" style="font-weight:normal">(this bill)</span>@endif</td>
                        <td class="nowrap">{{ $stage->due_on->format('M j, Y') }}</td>
                        <td class="right nowrap">{{ $pesos($stage->amount) }}</td>
                        <td class="right nowrap">{{ $stage->amount - $stageLeft ? $pesos($stage->amount - $stageLeft) : '' }}</td>
                        <td class="right nowrap">{{ $pesos($stageLeft) }}</td>
                        <td>
                            @if ($stageLeft === 0)<span class="stamp paid">Paid</span>
                            @elseif ($stage->due_on->lt($today))<span class="stamp late">Overdue</span>
                            @elseif ($stageLeft < $stage->amount)<span class="stamp part">Part paid</span>
                            @else<span class="stamp open">Not due</span>@endif
                        </td>
                    </tr>
                @endforeach
                @php($stagesLeft = $stages->sum(fn ($s) => $unpaid[$s->id] ?? 0))
                <tr class="total"><td colspan="2">Project total</td><td class="right nowrap">{{ $pesos($stages->sum('amount')) }}</td><td class="right nowrap">{{ $pesos($stages->sum('amount') - $stagesLeft) }}</td><td class="right nowrap">{{ $pesos($stagesLeft) }}</td><td></td></tr>
            </tbody>
        </table>
    @endif

    @if ($left > 0)
        <div class="together">
            <h2>How to pay</h2>
            <div class="box">
                <div>Pay to <strong>{{ $payee }}</strong>. Write <strong>{{ $bill->billNumber() }}</strong> as the reference.</div>
                @if ($instructions)<div style="white-space:pre-line;margin-top:4px">{{ $instructions }}</div>@endif
                @if ($details)<div style="white-space:pre-line;margin-top:4px">{{ $details }}</div>@endif
            </div>
        </div>
        @if ($ways)
            {{-- Two to a row, the QR code large enough to scan from paper. Tables, because the PDF maker has no flexbox or grid. --}}
            <table style="margin-top:10px;border-collapse:separate;border-spacing:0 10px">
                @foreach (array_chunk($ways, 2) as $row)
                    <tr class="together">
                        @foreach ($row as $way)
                            @php($image = $way['qr'] ? \Illuminate\Support\Facades\Storage::disk(\App\Filament\Support\WaysToPay::DISK)->get($way['qr']) : null)
                            @php($mime = $image ? (new finfo(FILEINFO_MIME_TYPE))->buffer($image) : null)
                            {{-- The PDF maker reads JPEG by itself; other images need PHP's GD extension. --}}
                            @php($canShow = $mime === 'image/jpeg' || ($mime && extension_loaded('gd')))
                            <td style="width:50%;{{ $loop->first ? 'padding-right:6px' : 'padding-left:6px' }}">
                                <div style="border:1px solid #d4d4d8;border-radius:8px;padding:12px;text-align:center">
                                    <div style="font-weight:bold;font-size:13px">{{ $way['name'] }}</div>
                                    @if ($way['account'])<div style="margin-top:2px">{{ $way['account'] }}</div>@endif
                                    @if ($canShow)
                                        <img src="data:{{ $mime }};base64,{{ base64_encode($image) }}" style="width:220px;margin-top:8px" alt="">
                                    @elseif ($image)
                                        <div class="muted" style="margin-top:6px">QR code on your Billing page in the portal</div>
                                    @endif
                                </div>
                            </td>
                        @endforeach
                        @if (count($row) === 1)<td style="width:50%"></td>@endif
                    </tr>
                @endforeach
            </table>
        @endif
    @endif
@endsection
