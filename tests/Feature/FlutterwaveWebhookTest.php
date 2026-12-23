<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\WebhookStatus;
use App\Models\Checkout;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Payments\GatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\SendsWebhooks;
use Tests\TestCase;

class FlutterwaveWebhookTest extends TestCase
{
    use RefreshDatabase, SendsWebhooks;

    private Checkout $checkout;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->checkout = Checkout::open(Invoice::factory()->inUsd(15_050)->create(), 'flutterwave');
    }

    public function test_a_signed_charge_is_confirmed_and_major_units_become_cents(): void
    {
        $this->fakeFlutterwaveVerify($this->checkout);

        $this->flutterwaveWebhook($this->flutterwaveChargeCompleted($this->checkout))->assertOk();

        $payment = Payment::sole();
        $this->assertSame(15_050, $payment->amount);
        $this->assertSame('USD', $payment->currency);
        $this->assertSame('285959875', $payment->provider_transaction_id);
        $this->assertSame(InvoiceStatus::Paid, $this->checkout->invoice->fresh()->status);
    }

    public function test_the_older_verif_hash_header_is_accepted_too(): void
    {
        $this->fakeFlutterwaveVerify($this->checkout);

        $this->flutterwaveWebhook($this->flutterwaveChargeCompleted($this->checkout), legacyHeader: true)->assertOk();

        $this->assertSame(1, Payment::count());
    }

    public function test_a_wrong_hash_is_refused_with_either_header(): void
    {
        $event = $this->flutterwaveChargeCompleted($this->checkout);

        $this->flutterwaveWebhook($event, hash: 'guess')->assertUnauthorized();
        $this->flutterwaveWebhook($event, hash: 'guess', legacyHeader: true)->assertUnauthorized();

        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_without_a_webhook_hash_set_nothing_gets_in(): void
    {
        config(['payments.flutterwave.webhook_hash' => '']);
        $this->app->forgetInstance(GatewayManager::class);

        // Signed with an empty key, which is what a missing setting would otherwise allow.
        $this->flutterwaveWebhook($this->flutterwaveChargeCompleted($this->checkout), hash: '')->assertUnauthorized();
    }

    public function test_the_invoice_is_settled_with_the_amount_asked_not_the_amount_charged_with_fees(): void
    {
        $this->fakeFlutterwaveVerify($this->checkout, ['amount' => 150.5, 'charged_amount' => 152.61]);

        $this->flutterwaveWebhook($this->flutterwaveChargeCompleted($this->checkout))->assertOk();

        $this->assertSame(15_050, Payment::sole()->amount);
    }

    public function test_a_failed_charge_event_is_ignored_without_calling_flutterwave(): void
    {
        $event = $this->flutterwaveChargeCompleted($this->checkout);
        $event['data']['status'] = 'failed';

        $this->flutterwaveWebhook($event)->assertOk();

        $this->assertSame(WebhookStatus::Ignored, WebhookEvent::sole()->status);
        Http::assertNothingSent();
    }
}
