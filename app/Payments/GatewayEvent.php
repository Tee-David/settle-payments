<?php

namespace App\Payments;

/**
 * A webhook body, cut down to what this app acts on. It is only a hint: the amount and status
 * that get recorded always come from asking the provider again (VerifiedTransaction).
 */
final readonly class GatewayEvent
{
    public function __construct(
        public string $type,
        public ?string $reference,
        public bool $isSuccessfulCharge,
    ) {}
}
