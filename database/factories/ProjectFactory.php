<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\Telco;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'telco_id' => Telco::factory(),
            'title' => fake()->randomElement(['Server revamp', 'Core router setup', 'Proxmox cluster build']),
            'agreed_on' => now()->toDateString(),
        ];
    }
}
