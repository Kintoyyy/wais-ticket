<?php

namespace Database\Factories;

use App\Enums\OutageStatus;
use App\Models\Outage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Outage>
 */
class OutageFactory extends Factory
{
    public function definition(): array
    {
        return ['title' => fake()->sentence(3), 'status' => OutageStatus::Investigating];
    }
}
