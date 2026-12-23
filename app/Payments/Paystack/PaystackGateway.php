<?php

namespace App\Payments\Paystack;

use App\Models\Checkout;
use App\Models\Invoice;
use App\Payments\Concerns\SendsProviderRequests;
use App\Payments\PaymentGateway;
use App\Payments\ProviderRejected;
use Illuminate\Http\Client\PendingRequest;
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
