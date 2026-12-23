<?php

namespace Database\Factories;

use App\Enums\CheckoutStatus;
use App\Models\Checkout;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Checkout>
 */
class CheckoutFactory extends Factory
{
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory(),
            'provider' => 'paystack',
            'reference' => 'INV-TEST-'.Str::upper(Str::random(10)),
            'amount' => fn (array $attributes) => Invoice::query()->whereKey($attributes['invoice_id'])->firstOrFail()->balance(),
            'currency' => fn (array $attributes) => Invoice::query()->whereKey($attributes['invoice_id'])->firstOrFail()->currency,
            'status' => CheckoutStatus::Pending,
        ];
    }

    public function provider(string $provider): static
    {
        return $this->state(['provider' => $provider]);
    }
}
