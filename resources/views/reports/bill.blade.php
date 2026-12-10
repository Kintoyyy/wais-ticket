@extends('reports.layout')
@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
@section('title', "{$bill->billNumber()} {$telco->name}")
@section('company', $telco->name)
@section('about', "Bill {$bill->billNumber()} · issued {$issued->format('M j, Y')}")
@section('footer', 'This is a bill, not an official receipt. Send your proof of payment in the portal, or reply to the email it came with.')
@section('content')
    @include('reports.tiles', ['tiles' => [
        ['Amount', $pesos($bill->amount), null, false],
        ['Already paid', $pesos($bill->amount - $left), null, false],
        ['Due on', $bill->due_on->format('M j, Y'), $bill->due_on->lt($today) && $left > 0 ? 'Overdue' : null, false],
        ['Amount due', $pesos($left), null, true],
    ]])

    <h2>What it is for</h2>
    <table class="list">
        <thead><tr><th>Details</th><th class="right" style="width:22%">Amount</th></tr></thead>
        <tbody>
            <tr><td>{{ $bill->describe() }}@if ($bill->project?->description)<div class="muted" style="white-space:pre-line">{{ $bill->project->description }}</div>@endif</td><td class="right nowrap">{{ $pesos($bill->amount) }}</td></tr>
            @if ($bill->amount !== $left)
                <tr><td class="muted">Already paid</td><td class="right nowrap">-{{ $pesos($bill->amount - $left) }}</td></tr>
            @endif
            <tr class="total"><td>Amount due by {{ $bill->due_on->format('M j, Y') }}</td><td class="right nowrap">{{ $pesos($left) }}</td></tr>
        </tbody>
    </table>

    @if ($stages)
        <h2>All payments for {{ $bill->project->title }}</h2>
        <table class="list">
            <thead><tr><th>Payment</th><th style="width:18%">Due</th><th class="right" style="width:18%">Amount</th><th class="right" style="width:18%">Left to pay</th></tr></thead>
            <tbody>
                @foreach ($stages as $stage)
                    <tr @if ($stage->is($bill)) style="font-weight:bold" @endif>
                        <td>{{ $stage->note }}</td>
                        <td class="nowrap">{{ $stage->due_on->format('M j, Y') }}</td>
                        <td class="right nowrap">{{ $pesos($stage->amount) }}</td>
                        <td class="right nowrap">{{ ($unpaid[$stage->id] ?? 0) === 0 ? 'Paid' : $pesos($unpaid[$stage->id]) }}</td>
                    </tr>
                @endforeach
                <tr class="total"><td colspan="2">Project total</td><td class="right nowrap">{{ $pesos($stages->sum('amount')) }}</td><td class="right nowrap">{{ $pesos($stages->sum(fn ($s) => $unpaid[$s->id] ?? 0)) }}</td></tr>
            </tbody>
        </table>
    @endif

    <h2>How to pay</h2>
    <div class="box together">
        <div>Pay to: <strong>{{ $payee }}</strong></div>
        @if ($details)
            <div style="white-space:pre-line;margin-top:4px">{{ $details }}</div>
        @endif
        <div class="muted" style="margin-top:6px">Please write {{ $bill->billNumber() }} as the reference.</div>
    </div>
@endsection
