<?php

namespace Database\Factories;

use App\Enums\BillingCycle;
use App\Models\Retainer;
use App\Models\Telco;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Retainer>
 */
class RetainerFactory extends Factory
{
    public function definition(): array
    {
        return ['telco_id' => Telco::factory(), 'amount' => 5000000, 'cycle' => BillingCycle::Monthly, 'due_day' => 5, 'starts_on' => '2026-01-01'];
    }
}
