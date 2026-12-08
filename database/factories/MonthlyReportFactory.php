<?php

namespace Database\Factories;

use App\Models\MonthlyReport;
use App\Models\Telco;
use App\Services\Reports\MonthlyReports;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MonthlyReport>
 */
class MonthlyReportFactory extends Factory
{
    public function definition(): array
    {
        return ['telco_id' => Telco::factory(), 'month' => '2026-11-01',
            'data' => fn (array $attributes) => app(MonthlyReports::class)->draft(Telco::find($attributes['telco_id']), CarbonImmutable::parse('2020-01-01'))->data];
    }

    public function shared(): static
    {
        return $this->state(['shared_at' => now()]);
    }
}
