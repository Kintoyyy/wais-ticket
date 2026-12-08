<?php

namespace App\Http\Controllers;

use App\Models\Telco;
use App\Models\Transaction;
use App\Services\Billing\Ledger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class StatementController
{
    public function __invoke(Request $request, Telco $telco, Ledger $ledger): Response
    {
        Gate::authorize('viewAny', Transaction::class);

        $dates = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'until' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $from = CarbonImmutable::parse($dates['from']);
        $until = CarbonImmutable::parse($dates['until']);

        return Pdf::loadView('reports.statement', ['telco' => $telco, 'from' => $from, 'until' => $until, ...$ledger->statement($telco, $from, $until)])
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)
            ->download(str("{$telco->code} statement {$from->format('Y-m-d')} {$until->format('Y-m-d')}")->slug().'.pdf');
    }
}
