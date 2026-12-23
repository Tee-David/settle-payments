<?php

namespace App\Payments\Paystack;

use App\Models\Checkout;
use App\Models\Invoice;
use App\Payments\Concerns\SendsProviderRequests;
use App\Payments\GatewayEvent;
use App\Payments\PaymentGateway;
use App\Payments\ProviderRejected;
use App\Payments\VerifiedTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Paystack (https://paystack.com/docs/api). Paystack takes and reports amounts in minor units.
 */
final class PaystackGateway implements PaymentGateway
{
    use SendsProviderRequests;

    public function __construct(
        private readonly string $secretKey,
        private readonly string $baseUrl = 'https://api.paystack.co',
        private readonly string $webhookSecret = '',
        private readonly int $toleranceSeconds = 300,
    ) {}

    public function name(): string
    {
        return 'paystack';
    }

    public function isConfigured(): bool
    {
        return $this->secretKey !== '';
    }

    public function startCheckout(Checkout $checkout, Invoice $invoice, string $returnUrl): string
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/transaction/initialize', [
            'email' => $invoice->customer_email,
            'amount' => $checkout->amount,
            'currency' => $checkout->currency,
            'reference' => $checkout->reference,
            'callback_url' => $returnUrl,
            'metadata' => ['invoice_number' => $invoice->number],
        ]));

        $url = $response->json('data.authorization_url');

        if ($response->failed() || ! is_string($url)) {
            throw ProviderRejected::from($this->label(), (string) ($response->json('message') ?? 'HTTP '.$response->status()));
        }

        return $url;
    }

    /**
     * Paystack signs webhooks in one of two ways, both HMAC-SHA512 over the raw body:
     *
     * - Paystack-Signature: t=<unix time>,v1=<key id>:<signature>. The signed text is "<t>.<body>",
     *   keyed with the webhook signing secret. The timestamp stops a captured request from being
     *   replayed later, and during a secret rotation Paystack sends one v1 for each secret.
     * - x-paystack-signature: the older scheme, keyed with the API secret key, with no timestamp.
     *
     * Once a signing secret is configured, the older header is refused, so an attacker cannot fall
     * back to the weaker scheme. Every comparison is constant-time.
     */
    public function hasValidSignature(Request $request): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        if ($this->webhookSecret !== '') {
            return $this->hasValidTimestampedSignature((string) $request->header('paystack-signature'), $request->getContent());
        }

        $signature = $request->header('x-paystack-signature');

        return is_string($signature) && $signature !== ''
            && hash_equals(hash_hmac('sha512', $request->getContent(), $this->secretKey), strtolower($signature));
    }

    private function hasValidTimestampedSignature(string $header, string $body): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && str_contains($value, ':')) {
                $signatures[] = substr($value, strpos($value, ':') + 1);
            }
        }

        if ($timestamp === null || $signatures === [] || abs(time() - $timestamp) > $this->toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha512', $timestamp.'.'.$body, $this->webhookSecret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower($signature))) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $payload */
    public function parseEvent(array $payload): GatewayEvent
    {
        $type = (string) ($payload['event'] ?? '');
        $reference = $payload['data']['reference'] ?? null;

        return new GatewayEvent(
            type: $type,
            reference: is_string($reference) && $reference !== '' ? $reference : null,
            isSuccessfulCharge: $type === 'charge.success',
        );
    }

    public function verifyTransaction(string $reference): ?VerifiedTransaction
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('/transaction/verify/'.rawurlencode($reference)));

        // Paystack answers 400 or 404 for a reference it has never seen.
        if (in_array($response->status(), [400, 404], true)) {
            return null;
        }

        if ($response->failed() || $response->json('status') !== true) {
            throw ProviderRejected::from($this->label(), (string) ($response->json('message') ?? 'HTTP '.$response->status()));
        }

        $data = $response->json('data');

        return new VerifiedTransaction(
            reference: (string) ($data['reference'] ?? ''),
            successful: ($data['status'] ?? null) === 'success',
            amount: (int) ($data['amount'] ?? 0),
            currency: strtoupper((string) ($data['currency'] ?? '')),
            transactionId: isset($data['id']) ? (string) $data['id'] : null,
            channel: isset($data['channel']) ? (string) $data['channel'] : null,
            paidAt: isset($data['paid_at']) ? CarbonImmutable::parse($data['paid_at']) : null,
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
        return 'Paystack';
    }
}
