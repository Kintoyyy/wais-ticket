<?php

namespace Database\Factories;

use App\Enums\ChangeStatus;
use App\Models\ChangeRequest;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChangeRequest>
 */
class ChangeRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'telco_id' => fn (array $attributes) => Ticket::find($attributes['ticket_id'])->telco_id,
            'title' => fake()->sentence(4), 'risk' => 'low', 'plan' => fake()->sentence(), 'rollback_plan' => fake()->sentence(),
            'status' => ChangeStatus::Pending,
        ];
    }
}
