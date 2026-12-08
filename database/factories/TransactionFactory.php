<?php

namespace Database\Factories;

use App\Enums\TransactionType;
use App\Models\Telco;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Transaction>
 */
class TransactionFactory extends Factory
{
    public function definition(): array
    {
        return ['telco_id' => Telco::factory(), 'type' => TransactionType::Payment, 'amount' => 5000000, 'occurred_on' => '2026-12-01'];
    }

    public function charge(string $due): static
    {
        return $this->state(['type' => TransactionType::Charge, 'occurred_on' => $due, 'due_on' => $due]);
    }
}
