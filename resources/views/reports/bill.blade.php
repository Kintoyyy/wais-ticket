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
        @if ($instructions)
            <div style="white-space:pre-line;margin-top:4px">{{ $instructions }}</div>
        @endif
        @if ($details)
            <div style="white-space:pre-line;margin-top:4px">{{ $details }}</div>
        @endif
        <div class="muted" style="margin-top:6px">Please write {{ $bill->billNumber() }} as the reference.</div>
    </div>
    @if ($ways)
        {{-- Two to a row. Tables, because the PDF maker has no flexbox or grid. --}}
        <table class="together" style="margin-top:10px;border-collapse:separate;border-spacing:0 8px">
            @foreach (array_chunk($ways, 2) as $row)
                <tr>
                    @foreach ($row as $way)
                        <td style="width:50%;padding-right:10px">
                            <table style="border:1px solid #d4d4d8;border-radius:8px"><tr>
                                @php($image = $way['qr'] ? \Illuminate\Support\Facades\Storage::disk(\App\Filament\Support\WaysToPay::DISK)->get($way['qr']) : null)
                                @php($mime = $image ? (new finfo(FILEINFO_MIME_TYPE))->buffer($image) : null)
                                {{-- The PDF maker reads JPEG by itself; other images need PHP's GD extension. --}}
                                @php($canShow = $mime === 'image/jpeg' || ($mime && extension_loaded('gd')))
                                @if ($canShow)
                                    <td style="width:110px;padding:8px"><img src="data:{{ $mime }};base64,{{ base64_encode($image) }}" style="width:100px;height:100px" alt=""></td>
                                @endif
                                <td style="padding:8px;vertical-align:middle"><div style="font-weight:bold;font-size:12px">{{ $way['name'] }}</div>@if ($way['account'])<div>{{ $way['account'] }}</div>@endif
                                    @if ($image && ! $canShow)<div class="muted">QR code on your Billing page in the portal</div>@endif</td>
                            </tr></table>
                        </td>
                    @endforeach
                    @if (count($row) === 1)<td style="width:50%"></td>@endif
                </tr>
            @endforeach
        </table>
    @endif
@endsection
