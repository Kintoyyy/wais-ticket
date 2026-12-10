@extends('reports.layout')
@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
@section('title', "{$payment->receiptNumber()} {$telco->name}")
@section('footer', "{$title} {$payment->receiptNumber()}. Keep it for your records.")
@section('header')
    @include('reports.billing-head', [
        'title' => strtoupper($title), 'to' => $telco, 'toLabel' => 'Received from',
        'meta' => array_values(array_filter([
            ['Receipt number', $payment->receiptNumber()],
            ['Date paid', $payment->occurred_on->format('M j, Y')],
            $payment->method ? ['Paid by', $payment->method->getLabel()] : null,
            $payment->reference ? ['Reference', $payment->reference] : null,
        ])),
        'side' => '<div class="due-box"><div class="caption">Amount received</div><div class="big">'.e($pesos($payment->amount)).'</div><div class="muted">Thank you for your payment.</div></div>',
    ])
@endsection
@section('content')
    <div class="box" style="margin-bottom:14px">
        Received from <strong>{{ $telco->name }}</strong> the sum of
        <strong>{{ \App\Services\Billing\Ledger::inWords($payment->amount) }}</strong> ({{ $pesos($payment->amount) }}){{ $lines->isNotEmpty() ? ' in payment of the bills below.' : '.' }}
    </div>

    <table class="list">
        <thead><tr><th style="width:15%">Bill</th><th>For</th><th class="right" style="width:18%">Paid now</th><th class="right" style="width:18%">Still owed</th></tr></thead>
        <tbody>
            @forelse ($lines as $line)
                <tr>
                    <td class="nowrap">{{ $line['bill']->billNumber() }}</td>
                    <td>{{ $line['bill']->describe() }}<div class="muted">Due {{ $line['bill']->due_on->format('M j, Y') }}</div></td>
                    <td class="right nowrap">{{ $pesos($line['amount']) }}</td>
                    <td class="right nowrap">@if ($line['left'] === 0)<span class="stamp paid">Paid in full</span>@else{{ $pesos($line['left']) }}@endif</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">Not applied to a bill yet. It counts toward your next one.</td></tr>
            @endforelse
            @if ($lines->isNotEmpty() && $ahead > 0)
                <tr><td></td><td class="muted">Paid ahead, for your next bill</td><td class="right nowrap">{{ $pesos($ahead) }}</td><td></td></tr>
            @endif
            <tr class="total"><td colspan="2">Total received</td><td class="right nowrap">{{ $pesos($payment->amount) }}</td><td></td></tr>
        </tbody>
    </table>

    <table class="sum" style="margin-top:14px">
        <tr class="grand"><td style="width:52%;background:none;border-top:0"></td><td>{{ $balance > 0 ? 'You still owe in all' : 'Your account is fully paid' }}</td><td class="right nowrap" style="width:24%">{{ $pesos($balance) }}</td></tr>
    </table>

    <table style="margin-top:40px" class="together"><tr>
        <td style="width:55%"></td>
        <td style="text-align:center">
            <div style="font-weight:bold;font-size:12px">{{ $payment->createdBy?->name ?? $from['name'] }}</div>
            <div style="border-top:1px solid #18181b;margin-top:4px;padding-top:3px" class="muted">Received by, for {{ $from['name'] }}</div>
        </td>
    </tr></table>
@endsection
