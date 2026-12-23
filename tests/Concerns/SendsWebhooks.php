<?php

namespace Tests\Concerns;

use App\Models\Checkout;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Builds signed webhook deliveries and fakes the providers' verify endpoints, the way each
 * provider really sends and answers them.
 */
trait SendsWebhooks
{
    protected function paystackWebhook(array $event, ?string $key = 'sk_test_paystack'): TestResponse
    {
        $body = json_encode($event);

        return $this->call('POST', '/webhooks/paystack', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, (string) $key),
        ], content: $body);
    }

    /**
     * Paystack's newer scheme: Paystack-Signature: t=<time>,v1=<key id>:<HMAC-SHA512 of "t.body">.
     *
     * @param  list<string>  $secrets  one v1 per secret, as during a secret rotation
     */
    protected function paystackSignedWebhook(array $event, array $secrets = ['whsec_test'], ?int $timestamp = null): TestResponse
    {
        $body = json_encode($event);
        $timestamp ??= time();
        $parts = ["t={$timestamp}"];

        foreach ($secrets as $i => $secret) {
            $parts[] = "v1=whk_key{$i}:".hash_hmac('sha512', $timestamp.'.'.$body, $secret);
        }

        return $this->call('POST', '/webhooks/paystack', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_PAYSTACK_SIGNATURE' => implode(',', $parts),
        ], content: $body);
    }

    protected function flutterwaveWebhook(array $event, string $hash = 'flutterwave-test-hash', bool $legacyHeader = false): TestResponse
    {
        $body = json_encode($event);
        $header = $legacyHeader
            ? ['HTTP_VERIF_HASH' => $hash]
            : ['HTTP_FLUTTERWAVE_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, $hash, true))];

        return $this->call('POST', '/webhooks/flutterwave', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            ...$header,
        ], content: $body);
    }

    protected function paystackChargeSuccess(Checkout $checkout, array $extra = []): array
    {
        return ['event' => 'charge.success', 'data' => [
            'id' => 4_099_260_516,
            'reference' => $checkout->reference,
            'amount' => $checkout->amount,
            'currency' => $checkout->currency,
            'status' => 'success',
            ...$extra,
        ]];
    }

    protected function flutterwaveChargeCompleted(Checkout $checkout): array
    {
        return ['event' => 'charge.completed', 'data' => [
            'id' => 285_959_875,
            'tx_ref' => $checkout->reference,
            'amount' => (float) ($checkout->amount / 100),
            'currency' => $checkout->currency,
            'status' => 'successful',
        ]];
    }

    /** Paystack's answer to GET /transaction/verify/{reference}. */
    protected function fakePaystackVerify(Checkout $checkout, array $data = [], int $status = 200): void
    {
        Http::fake(["api.paystack.co/transaction/verify/{$checkout->reference}" => Http::response([
            'status' => $status === 200,
            'message' => 'Verification successful',
            'data' => [
                'id' => 4_099_260_516,
                'status' => 'success',
                'reference' => $checkout->reference,
                'amount' => $checkout->amount,
                'currency' => $checkout->currency,
                'channel' => 'card',
                'paid_at' => '2026-12-20T10:15:04.000Z',
                ...$data,
            ],
        ], $status)]);
    }

    /** Flutterwave's answer to GET /v3/transactions/verify_by_reference. */
    protected function fakeFlutterwaveVerify(Checkout $checkout, array $data = []): void
    {
        Http::fake(["api.flutterwave.com/v3/transactions/verify_by_reference?tx_ref={$checkout->reference}" => Http::response([
            'status' => 'success',
            'message' => 'Transaction fetched successfully',
            'data' => [
                'id' => 285_959_875,
                'tx_ref' => $checkout->reference,
                'amount' => $checkout->amount / 100,
                'charged_amount' => $checkout->amount / 100 + 1.4,
                'currency' => $checkout->currency,
                'status' => 'successful',
                'payment_type' => 'card',
                'created_at' => '2026-12-20T10:15:04.000Z',
                ...$data,
            ],
        ])]);
    }
}
