<?php

namespace App\Payments;

use App\Models\Checkout;
use App\Models\Invoice;
use Illuminate\Http\Request;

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

    /**
     * Checks that a webhook really came from the provider, against the raw body exactly as it
     * arrived. Must compare in constant time.
     */
    public function hasValidSignature(Request $request): bool;

    /**
     * Reads the parts of a webhook body that matter here. Called only after the signature check.
     *
     * @param  array<string, mixed>  $payload
     */
    public function parseEvent(array $payload): GatewayEvent;

    /**
     * Asks the provider about a transaction by our reference. Returns null when the provider has
     * no such transaction.
     *
     * @throws ProviderException
     */
    public function verifyTransaction(string $reference): ?VerifiedTransaction;
}
