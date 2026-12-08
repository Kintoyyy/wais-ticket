<?php

namespace Database\Factories;

use App\Enums\TicketSource;
use App\Models\Telco;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ticket>
 */
class TicketFactory extends Factory
{
    public function definition(): array
    {
        return [
            'telco_id' => Telco::factory(),
            'source' => TicketSource::Portal,
            'subject' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'last_activity_at' => now(),
        ];
    }
}
