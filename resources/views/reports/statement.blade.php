@extends('reports.layout')
@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
@php([$charges, $payments] = collect($rows)->pluck('entry')->partition(fn ($t) => $t->type->addsToBalance()))
@php($charged = $charges->sum('amount'))
@php($paid = $payments->sum('amount'))
@section('title', "{$telco->name} statement")
@section('company', $telco->name)
@section('about', "Statement of account, {$from->format('M j, Y')} to {$until->format('M j, Y')}")
@section('footer', 'This is a statement of account, not an official receipt.')
@section('content')
    @include('reports.tiles', ['tiles' => [
        ['Balance before', $pesos($opening), null, false],
        ['Charged', $pesos($charged), null, false],
        ['Paid', $pesos($paid), null, false],
        $closing < 0 ? ['Paid in advance', $pesos(-$closing), null, true] : ['Balance due', $pesos($closing), null, true],
    ]])
    <h2>Charges and payments</h2>
    <table class="list">
        <thead><tr><th style="width:15%">Date</th><th>Details</th><th class="right" style="width:17%">Charged</th><th class="right" style="width:17%">Paid</th><th class="right" style="width:17%">Balance</th></tr></thead>
        <tbody>
            <tr><td class="nowrap">{{ $from->format('M j, Y') }}</td><td colspan="3" class="muted">Balance before this</td><td class="right nowrap">{{ $pesos($opening) }}</td></tr>
            @foreach ($rows as ['entry' => $t, 'balance' => $balance])
                <tr>
                    <td class="nowrap">{{ $t->occurred_on->format('M j, Y') }}</td>
                    <td>{{ $t->type === \App\Enums\TransactionType::Charge && filled($t->note) ? $t->note : $t->type->getLabel() }}@if (filled($details = collect([$t->period(), $t->method?->getLabel(), $t->reference ? 'Ref. '.$t->reference : null])->filter()->implode(', ')))<div class="muted">{{ $details }}</div>@endif</td>
                    <td class="right nowrap">{{ $t->type->addsToBalance() ? $pesos($t->amount) : '' }}</td>
                    <td class="right nowrap">{{ $t->type->addsToBalance() ? '' : $pesos($t->amount) }}</td>
                    <td class="right nowrap">{{ $pesos($balance) }}</td>
                </tr>
            @endforeach
            <tr class="total"><td></td><td>Total</td><td class="right nowrap">{{ $pesos($charged) }}</td><td class="right nowrap">{{ $pesos($paid) }}</td><td class="right nowrap">{{ $pesos($closing) }}</td></tr>
        </tbody>
    </table>
@endsection
