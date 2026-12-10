@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
@php($today = \App\Services\Billing\Ledger::today())
<div style="display:grid;gap:.75rem;font-size:.875rem">
    @if ($project->description)
        <div style="white-space:pre-line;opacity:.8">{{ $project->description }}</div>
    @endif
    <table style="width:100%;border-collapse:collapse">
        <thead><tr style="text-align:left;opacity:.7"><th style="padding:.375rem .5rem">Payment</th><th style="padding:.375rem .5rem">Due</th><th style="padding:.375rem .5rem;text-align:right">Amount</th><th style="padding:.375rem .5rem;text-align:right">Left</th><th></th></tr></thead>
        <tbody>
            @foreach ($project->stages()->get() as $stage)
                @php($left = $unpaid[$stage->id] ?? 0)
                <tr style="border-top:1px solid rgb(128 128 128 / .2)">
                    <td style="padding:.375rem .5rem">{{ $stage->note }}</td>
                    <td style="padding:.375rem .5rem;{{ $left > 0 && $stage->due_on->lt($today) ? 'color:#dc2626' : '' }}">{{ $stage->due_on->format('M j, Y') }}</td>
                    <td style="padding:.375rem .5rem;text-align:right">{{ $pesos($stage->amount) }}</td>
                    <td style="padding:.375rem .5rem;text-align:right">{{ $left === 0 ? 'Paid' : $pesos($left) }}</td>
                    <td style="padding:.375rem .5rem;text-align:right;white-space:nowrap">
                        <a href="{{ route('bills.pdf', $stage) }}" target="_blank" style="text-decoration:underline">Bill</a>
                        @if ($stage->billed_at)<span style="opacity:.6"> · emailed {{ $stage->billed_at->timezone(config('app.display_timezone'))->format('M j') }}</span>@endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div style="opacity:.7">To email a bill now, open the Payments tab and choose Email bill on its row.</div>
</div>
