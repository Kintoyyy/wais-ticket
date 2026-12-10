@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
<x-filament-panels::page>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(11rem,1fr));gap:1rem">
        <x-filament::section><div style="opacity:.7;font-size:.875rem">You owe</div><div style="font-size:1.5rem;font-weight:600">{{ $pesos(max(0, $account['balance'])) }}</div></x-filament::section>
        <x-filament::section><div style="opacity:.7;font-size:.875rem">Overdue</div><div style="font-size:1.5rem;font-weight:600;{{ $account['overdue'] ? 'color:#dc2626' : '' }}">{{ $pesos($account['overdue']) }}</div></x-filament::section>
        <x-filament::section><div style="opacity:.7;font-size:.875rem">Next due</div><div style="font-size:1.5rem;font-weight:600">{{ $due->first()?->due_on->format('M j, Y') ?? 'Nothing' }}</div></x-filament::section>
    </div>

    <x-filament::section heading="Bills to pay" :description="$due->isEmpty() ? 'You are all paid up. Thank you.' : null">
        @if ($due->isNotEmpty())
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                    <thead><tr style="text-align:left;opacity:.7"><th style="padding:.5rem">Bill</th><th style="padding:.5rem">For</th><th style="padding:.5rem">Pay to</th><th style="padding:.5rem">Due</th><th style="padding:.5rem;text-align:right">Amount due</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($due as $bill)
                            @php($late = $bill->due_on->lt($today))
                            <tr style="border-top:1px solid rgb(128 128 128 / .2)">
                                <td style="padding:.5rem;white-space:nowrap">{{ $bill->billNumber() }}</td>
                                <td style="padding:.5rem">{{ $bill->describe() }}</td>
                                <td style="padding:.5rem">{{ \App\Services\Billing\Ledger::payeeName($bill->project?->payee ?? $bill->retainer?->payee) }}</td>
                                <td style="padding:.5rem;white-space:nowrap;{{ $late ? 'color:#dc2626;font-weight:600' : '' }}">{{ $bill->due_on->format('M j, Y') }}{{ $late ? ' (overdue)' : '' }}</td>
                                <td style="padding:.5rem;text-align:right;white-space:nowrap">{{ $pesos($account['unpaid'][$bill->id]) }}@if ($account['unpaid'][$bill->id] !== $bill->amount)<div style="opacity:.6;font-size:.75rem">of {{ $pesos($bill->amount) }}</div>@endif</td>
                                <td style="padding:.5rem;text-align:right"><x-filament::link :href="route('bills.pdf', $bill)" target="_blank" icon="heroicon-m-document-arrow-down">PDF</x-filament::link></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @if ($payees)
        <x-filament::section heading="Where to pay" description="Write the bill number as the reference. Then send us the proof with the button at the top.">
            @if ($instructions)
                <div style="white-space:pre-line;margin-bottom:1rem;padding:.75rem 1rem;border-left:3px solid rgb(13 148 136);background:rgb(13 148 136 / .08);border-radius:.25rem;font-size:.875rem">{{ $instructions }}</div>
            @endif
            <div style="display:grid;gap:1.25rem">
                @foreach ($payees as $payee)
                    <div>
                        <div style="font-weight:600">Pay {{ $payee['name'] }}</div>
                        <div style="opacity:.7;font-size:.8125rem">For {{ implode(', ', $payee['for']) }}</div>
                        @if ($payee['ways'])
                            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(17rem,1fr));gap:.75rem;margin-top:.625rem">
                                @foreach ($payee['ways'] as $way)
                                    <div style="border:1px solid rgb(128 128 128 / .25);border-radius:.75rem;padding:.875rem;display:grid;gap:.5rem;justify-items:start">
                                        <div><div style="font-weight:600">{{ $way['name'] }}</div>@if ($way['account'])<div style="font-size:.875rem;overflow-wrap:anywhere">{{ $way['account'] }}</div>@endif</div>
                                        @if ($way['qr'])
                                            @php($qrUrl = \Illuminate\Support\Facades\Storage::disk(\App\Filament\Support\WaysToPay::DISK)->url($way['qr']))
                                            <a href="{{ $qrUrl }}" target="_blank" title="Open the QR code"><img src="{{ $qrUrl }}" alt="{{ $way['name'] }} QR code" style="width:100%;max-width:18rem;max-height:24rem;object-fit:contain;background:#fff;border-radius:.5rem"></a>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                        @if ($payee['details'])
                            <div style="white-space:pre-line;margin-top:.5rem;font-size:.875rem">{{ $payee['details'] }}</div>
                        @elseif (! $payee['ways'])
                            <div style="margin-top:.5rem;font-size:.875rem;opacity:.8">Ask us for their payment details.</div>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    @if ($payments->isNotEmpty())
        <x-filament::section heading="Payments received" description="Every payment we have confirmed, each with its receipt.">
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                    <thead><tr style="text-align:left;opacity:.7"><th style="padding:.5rem">Receipt</th><th style="padding:.5rem">Paid</th><th style="padding:.5rem">How</th><th style="padding:.5rem;text-align:right">Amount</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($payments as $payment)
                            <tr style="border-top:1px solid rgb(128 128 128 / .2)">
                                <td style="padding:.5rem;white-space:nowrap">{{ $payment->receiptNumber() }}</td>
                                <td style="padding:.5rem;white-space:nowrap">{{ $payment->occurred_on->format('M j, Y') }}</td>
                                <td style="padding:.5rem">{{ $payment->method?->getLabel() }}@if ($payment->reference)<div style="opacity:.6;font-size:.75rem">Ref. {{ $payment->reference }}</div>@endif</td>
                                <td style="padding:.5rem;text-align:right;white-space:nowrap">{{ $pesos($payment->amount) }}</td>
                                <td style="padding:.5rem;text-align:right"><x-filament::link :href="route('receipts.pdf', $payment)" target="_blank" icon="heroicon-m-document-arrow-down">Receipt</x-filament::link></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section heading="Proof you sent" :description="$submissions->isEmpty() ? 'Nothing sent yet.' : null">
        @if ($submissions->isNotEmpty())
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                    <thead><tr style="text-align:left;opacity:.7"><th style="padding:.5rem">Paid</th><th style="padding:.5rem">For</th><th style="padding:.5rem;text-align:right">Amount</th><th style="padding:.5rem">Status</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($submissions as $submission)
                            <tr style="border-top:1px solid rgb(128 128 128 / .2)">
                                <td style="padding:.5rem;white-space:nowrap">{{ $submission->paid_on->format('M j, Y') }}</td>
                                <td style="padding:.5rem">{{ $submission->forWhat() }}@if ($submission->reference)<div style="opacity:.6;font-size:.75rem">Ref. {{ $submission->reference }}</div>@endif</td>
                                <td style="padding:.5rem;text-align:right;white-space:nowrap">{{ $pesos($submission->amount) }}</td>
                                <td style="padding:.5rem">
                                    <x-filament::badge :color="match ($submission->status) { 'accepted' => 'success', 'rejected' => 'danger', default => 'warning' }" style="display:inline-flex">
                                        {{ match ($submission->status) { 'accepted' => 'Accepted', 'rejected' => 'Not accepted', default => 'Being checked' } }}
                                    </x-filament::badge>
                                    @if ($submission->reject_reason)<div style="opacity:.7;font-size:.75rem;margin-top:.25rem">{{ $submission->reject_reason }}</div>@endif
                                </td>
                                <td style="padding:.5rem;text-align:right"><x-filament::link :href="route('payments.sent-proof', $submission)" target="_blank">Proof</x-filament::link></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    @if ($paid->isNotEmpty())
        <x-filament::section heading="Paid bills" collapsible collapsed>
            <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                <tbody>
                    @foreach ($paid as $bill)
                        <tr style="border-top:1px solid rgb(128 128 128 / .2)">
                            <td style="padding:.5rem;white-space:nowrap">{{ $bill->billNumber() }}</td>
                            <td style="padding:.5rem">{{ $bill->describe() }}</td>
                            <td style="padding:.5rem;text-align:right;white-space:nowrap">{{ $pesos($bill->amount) }}</td>
                            <td style="padding:.5rem;text-align:right"><x-filament::link :href="route('bills.pdf', $bill)" target="_blank">PDF</x-filament::link></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
