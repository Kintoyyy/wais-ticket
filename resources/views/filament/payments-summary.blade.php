@php($pesos = fn (int $c) => \App\Services\Billing\Ledger::pesos($c))
@php($billing = fn ($telco) => \App\Filament\Admin\Resources\TelcoResource::getUrl('view', ['record' => $telco, 'relation' => 'payments']))
@php($cell = 'padding:.5rem;border-top:1px solid rgb(128 128 128 / .2)')
<div style="display:grid;grid-template-columns:minmax(0,1fr);gap:1.5rem">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,10.5rem),1fr));gap:1rem">
        @foreach ([
            ['Owed to us', $pesos($owed), 'Everything unpaid', null],
            ['Overdue', $pesos($overdue->sum('left')), $overdue->count().' '.str('bill')->plural($overdue->count()).' past due', $overdue->isNotEmpty() ? '#dc2626' : null],
            ['Due in 30 days', $pesos($soon->sum('left')), $soon->count().' '.str('bill')->plural($soon->count()).($later ? ' · '.$pesos($later).' later' : ''), null],
            ['Proof to check', (string) $proof->count(), $proof->isNotEmpty() ? $pesos($proof->sum('amount')).' sent in the portal' : 'Nothing waiting', $proof->isNotEmpty() ? '#d97706' : null],
            ['Received in '.$today->format('F'), $pesos($thisMonth), $today->subMonth()->format('F').': '.$pesos($lastMonth), null],
        ] as [$label, $value, $more, $color])
            <x-filament::section>
                <div style="opacity:.7;font-size:.875rem">{{ $label }}</div>
                <div style="font-size:1.5rem;font-weight:600;line-height:1.3;{{ $color ? "color:{$color}" : '' }}">{{ $value }}</div>
                <div style="opacity:.7;font-size:.8125rem">{{ $more }}</div>
            </x-filament::section>
        @endforeach
    </div>

    @if ($proof->isNotEmpty())
        <x-filament::section heading="Proof waiting to be checked" description="Companies sent these from the portal. Accept or reject them on the company's Billing tab.">
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                    <thead><tr style="text-align:left;opacity:.7"><th style="padding:.5rem">Company</th><th style="padding:.5rem">For</th><th style="padding:.5rem">Paid</th><th style="padding:.5rem">Sent</th><th style="padding:.5rem;text-align:right">Amount</th><th></th></tr></thead>
                    <tbody>
                        @foreach ($proof as $submission)
                            <tr>
                                <td style="{{ $cell }}">{{ $submission->telco->name }}</td>
                                <td style="{{ $cell }}">{{ $submission->forWhat() }}@if ($submission->reference)<div style="opacity:.6;font-size:.75rem">Ref. {{ $submission->reference }}</div>@endif</td>
                                <td style="{{ $cell }};white-space:nowrap">{{ $submission->paid_on->format('M j, Y') }}</td>
                                <td style="{{ $cell }};white-space:nowrap">{{ $submission->created_at->diffForHumans() }}</td>
                                <td style="{{ $cell }};text-align:right;white-space:nowrap">{{ $pesos($submission->amount) }}</td>
                                <td style="{{ $cell }};text-align:right"><x-filament::link :href="$billing($submission->telco)">Check</x-filament::link></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif

    <x-filament::section heading="Overdue" :description="$overdue->isEmpty() ? 'Nothing is overdue.' : 'Oldest first.'">
        @if ($overdue->isNotEmpty())
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,8rem),1fr));gap:.75rem;margin-bottom:1rem">
                @foreach ($aging as $label => $amount)
                    <div style="border:1px solid rgb(128 128 128 / .25);border-radius:.5rem;padding:.5rem .75rem;{{ $amount ? '' : 'opacity:.55' }}">
                        <div style="font-size:.75rem;opacity:.7">{{ $label }}</div>
                        <div style="font-weight:600">{{ $pesos($amount) }}</div>
                    </div>
                @endforeach
            </div>
            @include('filament.payments-summary-bills', ['rows' => $overdue, 'late' => true])
        @endif
    </x-filament::section>

    <x-filament::section heading="Coming up in the next 30 days" :description="$soon->isEmpty() ? 'Nothing due in the next 30 days.' : null" collapsible>
        @if ($soon->isNotEmpty())
            @include('filament.payments-summary-bills', ['rows' => $soon, 'late' => false])
        @endif
    </x-filament::section>

    <h2 style="font-size:1.125rem;font-weight:600;margin-bottom:-.5rem">By company</h2>
</div>
