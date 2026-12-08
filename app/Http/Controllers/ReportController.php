<?php

namespace App\Http\Controllers;

use App\Models\MonthlyReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class ReportController
{
    public function __invoke(MonthlyReport $report): Response
    {
        Gate::authorize('view', $report);

        return Pdf::loadView('reports.pdf', ['report' => $report])
            ->setPaper('a4')
            ->setOption('isFontSubsettingEnabled', true)
            ->download(str("{$report->telco->code} {$report->month->format('Y-m')}")->slug().'.pdf');
    }
}
