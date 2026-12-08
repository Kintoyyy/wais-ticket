<?php

namespace Database\Factories;

use App\Models\AiNote;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiNote>
 */
class AiNoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subject_type' => Ticket::class,
            'subject_id' => Ticket::factory(),
            'state' => AiNote::READY,
            'result' => ['summary' => fake()->sentence(), 'next_steps' => [fake()->sentence()]],
        ];
    }
}
