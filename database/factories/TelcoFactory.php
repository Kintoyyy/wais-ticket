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

    /** Enough people to call that its manager can go straight in. */
    public function withContacts(int $count = 2): static
    {
        return $this->afterCreating(function (Telco $telco) use ($count): void {
            foreach (range(1, $count) as $level) {
                $telco->contacts()->create(['name' => fake()->name(), 'phone' => '0917'.fake()->numerify('#######'), 'escalation_level' => min($level, 4)]);
            }
        });
    }
}
