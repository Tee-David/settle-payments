<?php

namespace App\Payments;

use App\Models\Checkout;
use App\Models\Invoice;

/**
 * What the app needs from a payment provider. Each provider speaks its own API; everything past
 * this interface works the same for all of them.
 */
interface PaymentGateway
{
    /** The short name used in routes and stored on rows, such as "paystack". */
    public function name(): string;

    /** False when the keys for this provider are not set, which turns the provider off. */
    public function isConfigured(): bool;

    /**
     * Opens the provider's hosted checkout page for the checkout and returns its URL.
     *
     * @throws ProviderException
     */
    public function startCheckout(Checkout $checkout, Invoice $invoice, string $returnUrl): string;
}
