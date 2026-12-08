@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
@php($cell = 'padding:6px 8px 6px 0;border-bottom:1px solid #d4d4d8;vertical-align:top')
@php($money = 'padding:6px 0 6px 8px;border-bottom:1px solid #d4d4d8;vertical-align:top;text-align:right;white-space:nowrap')
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $telco->name }} statement</title>
<style>body { font-family: "DejaVu Sans", sans-serif; color: #18181b; font-size: 12px; } @page { margin: 48px 52px; } tr { page-break-inside: avoid; } th { color: #0f766e; text-align: left; } thead { display: table-header-group; }</style></head>
<body>
    <div style="color:#0f766e;font-weight:bold">{{ config('app.name') }}</div>
    <div style="font-size:22px;font-weight:bold;margin-top:4px">{{ $telco->name }}</div>
    <div style="color:#52525b;margin-bottom:18px">Statement for {{ $from->format('M j, Y') }} to {{ $until->format('M j, Y') }}</div>
    <table style="width:100%;border-collapse:collapse">
        <thead><tr><th style="{{ $cell }}">Date</th><th style="{{ $cell }}">Details</th><th style="{{ $money }}">Charged</th><th style="{{ $money }}">Paid</th><th style="{{ $money }}">Balance</th></tr></thead>
        <tbody>
            <tr><td style="{{ $cell }}"></td><td style="{{ $cell }}" colspan="3">Balance before {{ $from->format('M j, Y') }}</td><td style="{{ $money }}">{{ $pesos($opening) }}</td></tr>
            @foreach ($rows as ['entry' => $t, 'balance' => $balance])
                <tr>
                    <td style="{{ $cell }};white-space:nowrap">{{ $t->occurred_on->format('M j, Y') }}</td>
                    <td style="{{ $cell }}">{{ $t->type === \App\Enums\TransactionType::Charge && filled($t->note) ? $t->note : $t->type->getLabel() }}@if (filled($details = collect([$t->period(), $t->method?->getLabel(), $t->reference ? 'Ref. '.$t->reference : null])->filter()->implode(', ')))<div style="color:#52525b">{{ $details }}</div>@endif</td>
                    <td style="{{ $money }}">{{ $t->type->addsToBalance() ? $pesos($t->amount) : '' }}</td>
                    <td style="{{ $money }}">{{ $t->type->addsToBalance() ? '' : $pesos($t->amount) }}</td>
                    <td style="{{ $money }}">{{ $pesos($balance) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div style="font-size:16px;font-weight:bold;text-align:right;margin-top:18px">{{ $closing < 0 ? 'Paid in advance: '.$pesos(-$closing) : 'Balance due: '.$pesos($closing) }}</div>
    <div style="color:#52525b;margin-top:24px">This is a statement of account, not an official receipt.</div>
</body>
</html>
