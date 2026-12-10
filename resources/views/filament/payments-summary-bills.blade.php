{{-- $rows: list of {bill, telco, left}; $late: whether they are past due. --}}
<div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:.875rem">
        <thead><tr style="text-align:left;opacity:.7"><th style="padding:.5rem">Company</th><th style="padding:.5rem">Bill</th><th style="padding:.5rem">For</th><th style="padding:.5rem">Due</th><th style="padding:.5rem;text-align:right">Left to pay</th><th></th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td style="{{ $cell }}"><x-filament::link :href="$billing($row['telco'])" color="gray">{{ $row['telco']->name }}</x-filament::link></td>
                    <td style="{{ $cell }};white-space:nowrap">{{ $row['bill']->billNumber() }}</td>
                    <td style="{{ $cell }}">{{ $row['bill']->describe() }}</td>
                    <td style="{{ $cell }};white-space:nowrap">
                        {{ $row['bill']->due_on->format('M j, Y') }}
                        <div style="font-size:.75rem;{{ $late ? 'color:#dc2626' : 'opacity:.6' }}">
                            @if ($late){{ (int) $row['bill']->due_on->diffInDays($today) }} days late @elseif ($row['bill']->due_on->isSameDay($today)) today @else in {{ (int) $today->diffInDays($row['bill']->due_on) }} days @endif
                        </div>
                    </td>
                    <td style="{{ $cell }};text-align:right;white-space:nowrap">{{ $pesos($row['left']) }}@if ($row['left'] !== $row['bill']->amount)<div style="opacity:.6;font-size:.75rem">of {{ $pesos($row['bill']->amount) }}</div>@endif</td>
                    <td style="{{ $cell }};text-align:right"><x-filament::link :href="route('bills.pdf', $row['bill'])" target="_blank">PDF</x-filament::link></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
