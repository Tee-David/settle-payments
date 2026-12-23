<?php

namespace Database\Factories;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'customer_name' => fake()->name(),
            'customer_email' => fake()->unique()->safeEmail(),
            'currency' => 'NGN',
            'amount_due' => 2_500_000, // NGN 25,000.00
        ];
    }

    public function inUsd(int $cents = 15_000): static
    {
        return $this->state(['currency' => 'USD', 'amount_due' => $cents]);
    }
}
