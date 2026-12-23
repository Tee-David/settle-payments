<?php

namespace App\Payments;

use Carbon\CarbonImmutable;

/**
 * A transaction as the provider's own API reports it when asked directly. This is the only
 * source of the amount and currency that get recorded.
 */
final readonly class VerifiedTransaction
{
    public function __construct(
        public string $reference,
        public bool $successful,
        public int $amount,
        public string $currency,
        public ?string $transactionId = null,
        public ?string $channel = null,
        public ?CarbonImmutable $paidAt = null,
    ) {}
}
