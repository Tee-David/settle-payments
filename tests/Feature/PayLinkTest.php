<?php

namespace Tests\Feature;

use App\Enums\CheckoutStatus;
use App\Models\Checkout;
use App\Models\Invoice;
use App\Payments\GatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PayLinkTest extends TestCase
{
    use RefreshDatabase;

    private function payLink(Invoice $invoice, string $provider): string
    {
        return URL::temporarySignedRoute('pay', now()->addDay(), [$invoice, $provider]);
    }

    public function test_paystack_link_opens_a_checkout_for_the_balance_in_kobo(): void
    {
        Http::fake(['api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123'],
        ])]);
        $invoice = Invoice::factory()->create(['amount_due' => 2_500_000]);

        $this->get($this->payLink($invoice, 'paystack'))->assertRedirect('https://checkout.paystack.com/abc123');

        $checkout = Checkout::sole();
        $this->assertSame(2_500_000, $checkout->amount);
        $this->assertSame('paystack', $checkout->provider);
        $this->assertStringStartsWith($invoice->number.'-', $checkout->reference);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk_test_paystack')
            && $request['amount'] === 2_500_000
            && $request['reference'] === $checkout->reference
            && $request['email'] === $invoice->customer_email);
    }

    public function test_flutterwave_link_sends_the_amount_in_major_units(): void
    {
        Http::fake(['api.flutterwave.com/v3/payments' => Http::response([
            'status' => 'success',
            'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/xyz'],
        ])]);
        $invoice = Invoice::factory()->inUsd(15_050)->create();

        $this->get($this->payLink($invoice, 'flutterwave'))->assertRedirect('https://checkout.flutterwave.com/v3/hosted/pay/xyz');

        Http::assertSent(fn (Request $request) => $request['amount'] === '150.50'
            && $request['currency'] === 'USD'
            && $request['tx_ref'] === Checkout::sole()->reference);
    }

    public function test_a_link_that_was_changed_or_never_signed_is_refused(): void
    {
        $invoice = Invoice::factory()->create();
        $signed = $this->payLink($invoice, 'paystack');

        $this->get("/pay/{$invoice->number}/paystack")->assertForbidden();
        $this->get(str_replace('/paystack?', '/flutterwave?', $signed))->assertForbidden();
        $this->assertSame(0, Checkout::count());
    }

    public function test_a_paid_invoice_has_nothing_to_pay(): void
    {
        $invoice = Invoice::factory()->create();
        $invoice->forceFill(['amount_paid' => $invoice->amount_due, 'status' => 'paid'])->save();

        $this->get($this->payLink($invoice, 'paystack'))->assertStatus(409);
        $this->assertSame(0, Checkout::count());
    }

    public function test_when_the_provider_fails_the_payer_sees_an_error_and_the_checkout_is_marked_failed(): void
    {
        Http::fake(['api.paystack.co/*' => Http::response(['status' => false, 'message' => 'Invalid key'], 401)]);
        $invoice = Invoice::factory()->create();

        $this->get($this->payLink($invoice, 'paystack'))->assertStatus(502);

        $this->assertSame(CheckoutStatus::Failed, Checkout::sole()->status);
    }

    public function test_a_provider_without_keys_is_turned_off(): void
    {
        config(['payments.flutterwave.secret_key' => '']);
        $this->app->forgetInstance(GatewayManager::class);
        $invoice = Invoice::factory()->create();

        $this->get($this->payLink($invoice, 'flutterwave'))->assertStatus(503);
    }
}
