<?php

namespace App\Payments;

use App\Enums\WebhookStatus;
use App\Models\Payment;

final readonly class SettlementResult
{
    private function __construct(
        public WebhookStatus $status,
        public ?Payment $payment = null,
        public ?string $note = null,
    ) {}

    public static function recorded(Payment $payment, ?string $note = null): self
    {
        return new self(WebhookStatus::Processed, $payment, $note);
    }

    public static function alreadyRecorded(Payment $payment): self
    {
        return new self(WebhookStatus::Duplicate, $payment, 'This payment was already recorded.');
    }

    public static function unmatched(string $note): self
    {
        return new self(WebhookStatus::Unmatched, null, $note);
    }
}
