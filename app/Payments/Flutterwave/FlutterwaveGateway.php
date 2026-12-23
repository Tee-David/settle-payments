<?php

namespace App\Payments\Flutterwave;

use App\Models\Checkout;
use App\Models\Invoice;
use App\Payments\Concerns\SendsProviderRequests;
use App\Payments\Money;
use App\Payments\PaymentGateway;
use App\Payments\ProviderRejected;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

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
