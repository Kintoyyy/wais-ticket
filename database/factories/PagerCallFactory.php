<?php

namespace Database\Factories;

use App\Models\PagerCall;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PagerCall>
 */
class PagerCallFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ticket_id' => Ticket::factory(),
            'user_id' => User::factory(),
            'rings' => 1,
            'next_at' => now()->addMinute(),
        ];
    }
}
