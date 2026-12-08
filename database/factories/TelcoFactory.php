<?php

namespace Database\Factories;

use App\Models\Telco;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Telco>
 */
class TelcoFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company().' Telecom',
            'code' => strtoupper(fake()->unique()->lexify('?????')),
        ];
    }
}
