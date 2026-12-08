<?php

namespace App\Console\Commands;

use App\Models\Telco;
use App\Notifications\StaffAlert;
use App\Services\Reports\MonthlyReports;
use App\Services\Support\OnCall;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class MakeMonthlyReports extends Command
{
    protected $signature = 'reports:make {month? : YYYY-MM, last month when left out}';

    protected $description = 'Draft the monthly report for every company';

    public function handle(MonthlyReports $reports, OnCall $onCall): int
    {
        $month = $this->argument('month')
            ? CarbonImmutable::createFromFormat('!Y-m', $this->argument('month'))
            : CarbonImmutable::now(config('app.display_timezone'))->startOfMonth()->subMonth();

        $telcos = Telco::where('is_active', true)->get();
        $telcos->each(fn (Telco $telco) => $reports->draft($telco, $month));

        if ($telcos->isNotEmpty()) {
            Notification::send($onCall->supervisors(), new StaffAlert("{$month->format('F')} reports are ready to check", "Read each one, then share it with the company. {$telcos->count()} drafted.", url('/admin/reports')));
        }

        return self::SUCCESS;
    }
}
