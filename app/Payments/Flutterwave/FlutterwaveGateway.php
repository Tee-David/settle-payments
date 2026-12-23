<?php

namespace App\Payments\Flutterwave;

use App\Models\Checkout;
use App\Models\Invoice;
use App\Payments\Concerns\SendsProviderRequests;
use App\Payments\GatewayEvent;
use App\Payments\Money;
use App\Payments\PaymentGateway;
use App\Payments\ProviderRejected;
use App\Payments\VerifiedTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Flutterwave v3 (https://developer.flutterwave.com/v3.0). Unlike Paystack, Flutterwave takes and
 * reports amounts in major units, so every amount crosses this class through Money.
 */
final class FlutterwaveGateway implements PaymentGateway
{
    use SendsProviderRequests;

    public function __construct(
        private readonly string $secretKey,
        private readonly string $baseUrl = 'https://api.flutterwave.com',
        private readonly string $webhookHash = '',
    ) {}

    public function name(): string
    {
        return 'flutterwave';
    }

    public function isConfigured(): bool
    {
        return $this->secretKey !== '';
    }

    public function startCheckout(Checkout $checkout, Invoice $invoice, string $returnUrl): string
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/v3/payments', [
            'tx_ref' => $checkout->reference,
            'amount' => Money::toMajor($checkout->amount),
            'currency' => $checkout->currency,
            'redirect_url' => $returnUrl,
            'customer' => ['email' => $invoice->customer_email, 'name' => $invoice->customer_name],
            'meta' => ['invoice_number' => $invoice->number],
            'customizations' => ['title' => 'Invoice '.$invoice->number],
        ]));

        $url = $response->json('data.link');

        if ($response->failed() || $response->json('status') !== 'success' || ! is_string($url)) {
            throw ProviderRejected::from($this->label(), (string) ($response->json('message') ?? 'HTTP '.$response->status()));
        }

        return $url;
    }

    /**
     * Flutterwave signs webhooks with the secret hash from its dashboard. Newer deliveries carry
     * flutterwave-signature, a base64 HMAC-SHA256 of the raw body; older ones carry verif-hash,
     * the secret hash itself. Either is accepted, and neither works without the hash being set.
     */
    public function hasValidSignature(Request $request): bool
    {
        if (! $this->isConfigured() || $this->webhookHash === '') {
            return false;
        }

        $signature = $request->header('flutterwave-signature');

        if (is_string($signature) && $signature !== '') {
            $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $this->webhookHash, true));

            return hash_equals($expected, $signature);
        }

        $hash = $request->header('verif-hash');

        return is_string($hash) && $hash !== '' && hash_equals($this->webhookHash, $hash);
    }

    /** @param  array<string, mixed>  $payload */
    public function parseEvent(array $payload): GatewayEvent
    {
        $type = (string) ($payload['event'] ?? '');
        $reference = $payload['data']['tx_ref'] ?? null;

        return new GatewayEvent(
            type: $type,
            reference: is_string($reference) && $reference !== '' ? $reference : null,
            isSuccessfulCharge: $type === 'charge.completed' && ($payload['data']['status'] ?? null) === 'successful',
        );
    }

    public function verifyTransaction(string $reference): ?VerifiedTransaction
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('/v3/transactions/verify_by_reference', ['tx_ref' => $reference]));

        if (in_array($response->status(), [400, 404], true)) {
            return null;
        }

        if ($response->failed() || $response->json('status') !== 'success') {
            throw ProviderRejected::from($this->label(), (string) ($response->json('message') ?? 'HTTP '.$response->status()));
        }

        $data = $response->json('data');

        try {
            // Flutterwave reports "amount" (what was asked) and "charged_amount" (with any fee the
            // payer covered). The invoice is settled with what was asked.
            $amount = Money::fromMajor($data['amount'] ?? '');
        } catch (InvalidArgumentException) {
            throw ProviderRejected::from($this->label(), 'the amount in the answer is not readable');
        }

        return new VerifiedTransaction(
            reference: (string) ($data['tx_ref'] ?? ''),
            successful: ($data['status'] ?? null) === 'successful',
            amount: $amount,
            currency: strtoupper((string) ($data['currency'] ?? '')),
            transactionId: isset($data['id']) ? (string) $data['id'] : null,
            channel: isset($data['payment_type']) ? (string) $data['payment_type'] : null,
            paidAt: isset($data['created_at']) ? CarbonImmutable::parse($data['created_at']) : null,
        );
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withToken($this->secretKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }

    protected function label(): string
    {
        return 'Flutterwave';
    }
}
