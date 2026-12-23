<?php

namespace Tests\Feature;

use App\Enums\CheckoutStatus;
use App\Enums\InvoiceStatus;
use App\Enums\WebhookStatus;
use App\Models\Checkout;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Notifications\PaymentReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\SendsWebhooks;
use Tests\TestCase;

class PaystackWebhookTest extends TestCase
{
    use RefreshDatabase, SendsWebhooks;

    private Checkout $checkout;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->checkout = Checkout::factory()->create();
    }

    public function test_a_signed_charge_is_confirmed_with_paystack_and_settles_the_invoice(): void
    {
        $this->fakePaystackVerify($this->checkout);

        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();

        $payment = Payment::sole();
        $invoice = $this->checkout->invoice->fresh();
        $this->assertSame(2_500_000, $payment->amount);
        $this->assertSame('card', $payment->channel);
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame(0, $invoice->balance());
        $this->assertSame(CheckoutStatus::Completed, $this->checkout->fresh()->status);
        $this->assertSame(WebhookStatus::Processed, WebhookEvent::sole()->status);
        Http::assertSent(fn (Request $request) => $request->url() === "https://api.paystack.co/transaction/verify/{$this->checkout->reference}"
            && $request->hasHeader('Authorization', 'Bearer sk_test_paystack'));
        Notification::assertSentOnDemand(PaymentReceived::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === [$invoice->customer_email => $invoice->customer_name]);
    }

    public function test_a_wrong_or_missing_signature_is_refused_and_nothing_is_stored(): void
    {
        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout), key: 'sk_live_someone_else')->assertUnauthorized();
        $this->postJson('/webhooks/paystack', $this->paystackChargeSuccess($this->checkout))->assertUnauthorized();

        $this->assertSame(0, WebhookEvent::count());
        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_the_same_delivery_sent_again_is_stored_and_settled_once(): void
    {
        $this->fakePaystackVerify($this->checkout);
        $event = $this->paystackChargeSuccess($this->checkout);

        $this->paystackWebhook($event)->assertOk();
        $this->paystackWebhook($event)->assertOk();

        $this->assertSame(1, WebhookEvent::count());
        $this->assertSame(1, Payment::count());
        Http::assertSentCount(1);
    }

    public function test_a_second_event_about_the_same_payment_records_nothing_new(): void
    {
        $this->fakePaystackVerify($this->checkout);

        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();
        // Same charge, different body (Paystack adds fields between deliveries).
        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout, ['gateway_response' => 'Approved']))->assertOk();

        $this->assertSame(1, Payment::count());
        $this->assertSame(2_500_000, $this->checkout->invoice->fresh()->amount_paid);
        $this->assertSame(WebhookStatus::Duplicate, WebhookEvent::latest('id')->first()->status);
        Notification::assertSentOnDemandTimes(PaymentReceived::class, 1);
    }

    public function test_the_amount_is_taken_from_paystack_not_from_the_webhook_body(): void
    {
        // The body claims the full amount; Paystack says only NGN 100 was paid.
        $this->fakePaystackVerify($this->checkout, ['amount' => 10_000]);

        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();

        $event = WebhookEvent::sole();
        $this->assertSame(WebhookStatus::Unmatched, $event->status);
        $this->assertStringContainsString('NGN 100.00', $event->note);
        $this->assertSame(0, Payment::count());
        $this->assertSame(InvoiceStatus::Open, $this->checkout->invoice->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_a_payment_in_another_currency_is_not_recorded(): void
    {
        $this->fakePaystackVerify($this->checkout, ['currency' => 'USD']);

        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();

        $this->assertSame(WebhookStatus::Unmatched, WebhookEvent::sole()->status);
        $this->assertSame(0, Payment::count());
    }

    public function test_a_charge_paystack_does_not_report_as_successful_is_not_recorded(): void
    {
        $this->fakePaystackVerify($this->checkout, ['status' => 'abandoned']);

        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();

        $this->assertSame(WebhookStatus::Unmatched, WebhookEvent::sole()->status);
        $this->assertSame(0, Payment::count());
    }

    public function test_a_reference_we_never_issued_is_kept_for_a_person_to_check(): void
    {
        $stranger = Checkout::factory()->make(['reference' => 'SOMEONE-ELSES-REF']);
        $this->fakePaystackVerify($stranger);

        $this->paystackWebhook($this->paystackChargeSuccess($stranger))->assertOk();

        $event = WebhookEvent::sole();
        $this->assertSame(WebhookStatus::Unmatched, $event->status);
        $this->assertSame('SOMEONE-ELSES-REF', $event->reference);
        $this->assertSame(0, Payment::count());
    }

    public function test_events_that_are_not_charges_are_stored_and_ignored_without_calling_paystack(): void
    {
        $this->paystackWebhook(['event' => 'transfer.success', 'data' => ['reference' => 'TRF-1']])->assertOk();

        $this->assertSame(WebhookStatus::Ignored, WebhookEvent::sole()->status);
        Http::assertNothingSent();
    }

    public function test_an_oversized_body_is_refused_before_it_is_read(): void
    {
        config(['payments.webhooks.max_bytes' => 512]);
        $event = $this->paystackChargeSuccess($this->checkout, ['padding' => str_repeat('x', 1024)]);

        $this->paystackWebhook($event)->assertStatus(413);

        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_a_signed_body_that_is_not_json_is_refused(): void
    {
        $body = 'not json';

        $this->call('POST', '/webhooks/paystack', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_paystack'),
        ], content: $body)->assertStatus(400);
    }

    public function test_an_invoice_paid_through_two_pay_links_records_both_and_flags_the_overpayment(): void
    {
        $invoice = Invoice::factory()->create(['amount_due' => 500_000]);
        $first = Checkout::open($invoice, 'paystack');
        $second = Checkout::open($invoice, 'paystack');

        $this->fakePaystackVerify($first);
        $this->fakePaystackVerify($second);

        $this->paystackWebhook($this->paystackChargeSuccess($first))->assertOk();
        $this->paystackWebhook($this->paystackChargeSuccess($second))->assertOk();

        $this->assertSame(2, Payment::count());
        $this->assertSame(1_000_000, $invoice->fresh()->amount_paid);
        $this->assertStringContainsString('overpaid by NGN 5,000.00', WebhookEvent::latest('id')->first()->note);
    }
}
