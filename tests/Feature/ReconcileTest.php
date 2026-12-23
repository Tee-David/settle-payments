<?php

namespace Tests\Feature;

use App\Enums\CheckoutStatus;
use App\Models\Checkout;
use App\Models\Payment;
use App\Notifications\PaymentReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\SendsWebhooks;
use Tests\TestCase;

/**
 * payments:reconcile settles paid checkouts whose webhook never arrived.
 */
class ReconcileTest extends TestCase
{
    use RefreshDatabase, SendsWebhooks;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    private function pendingCheckout(int $minutesAgo): Checkout
    {
        $checkout = Checkout::factory()->create(['checkout_url' => 'https://checkout.paystack.com/x']);
        $checkout->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        return $checkout;
    }

    public function test_a_paid_checkout_with_no_webhook_is_settled_by_asking_the_provider(): void
    {
        $checkout = $this->pendingCheckout(30);
        $this->fakePaystackVerify($checkout);

        $this->artisan('payments:reconcile')->expectsOutputToContain('1 settled')->assertSuccessful();

        $this->assertSame(1, Payment::count());
        $this->assertSame(CheckoutStatus::Completed, $checkout->fresh()->status);
        Notification::assertSentOnDemandTimes(PaymentReceived::class, 1);
        $this->artisan('ledger:check')->assertSuccessful();
    }

    public function test_a_late_webhook_after_reconciliation_records_nothing_new(): void
    {
        $checkout = $this->pendingCheckout(30);
        $this->fakePaystackVerify($checkout);

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->paystackWebhook($this->paystackChargeSuccess($checkout))->assertOk();

        $this->assertSame(1, Payment::count());
        Notification::assertSentOnDemandTimes(PaymentReceived::class, 1);
    }

    public function test_abandoned_and_brand_new_checkouts_are_left_alone(): void
    {
        $abandoned = $this->pendingCheckout(30);
        $this->pendingCheckout(5); // the payer may still be on the checkout page
        $this->fakePaystackVerify($abandoned, ['status' => 'abandoned']);

        $this->artisan('payments:reconcile')->expectsOutputToContain('1 still pending')->assertSuccessful();

        $this->assertSame(0, Payment::count());
        Http::assertSentCount(1);
    }

    public function test_when_the_provider_is_down_nothing_is_recorded_and_the_next_run_tries_again(): void
    {
        $checkout = $this->pendingCheckout(30);
        Http::fake(["api.paystack.co/transaction/verify/{$checkout->reference}" => Http::response('Bad gateway', 502)]);

        $this->artisan('payments:reconcile')->expectsOutputToContain('1 provider unavailable')->assertSuccessful();

        $this->assertSame(CheckoutStatus::Pending, $checkout->fresh()->status);
    }

    public function test_a_paid_amount_that_does_not_match_fails_the_run_so_someone_looks(): void
    {
        $checkout = $this->pendingCheckout(30);
        $this->fakePaystackVerify($checkout, ['amount' => 10_000]);

        $this->artisan('payments:reconcile')->expectsOutputToContain('1 needs a person')->assertFailed();

        $this->assertSame(0, Payment::count());
    }
}
