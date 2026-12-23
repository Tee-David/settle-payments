<?php

namespace Tests\Feature;

use App\Models\Checkout;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Payments\GatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\SendsWebhooks;
use Tests\TestCase;

/**
 * Paystack's timestamped Paystack-Signature scheme, used once a webhook signing secret is set.
 */
class PaystackSignatureTest extends TestCase
{
    use RefreshDatabase, SendsWebhooks;

    private Checkout $checkout;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['payments.paystack.webhook_secret' => 'whsec_test']);
        $this->app->forgetInstance(GatewayManager::class);
        $this->checkout = Checkout::factory()->create();
    }

    public function test_a_fresh_timestamped_signature_is_accepted(): void
    {
        $this->fakePaystackVerify($this->checkout);

        $this->paystackSignedWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();

        $this->assertSame(1, Payment::count());
    }

    public function test_a_replay_older_than_five_minutes_is_refused(): void
    {
        $this->paystackSignedWebhook($this->paystackChargeSuccess($this->checkout), timestamp: time() - 301)->assertUnauthorized();
        $this->paystackSignedWebhook($this->paystackChargeSuccess($this->checkout), timestamp: time() + 301)->assertUnauthorized();

        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_the_older_header_is_refused_once_a_signing_secret_is_set(): void
    {
        // A valid legacy signature, keyed with the secret key. Accepting it would let an attacker
        // who learned the secret key skip the timestamp check.
        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertUnauthorized();

        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_during_a_secret_rotation_either_signature_is_enough(): void
    {
        $this->fakePaystackVerify($this->checkout);

        // Paystack sends one v1 per secret while both are live; we only know the new one.
        $this->paystackSignedWebhook($this->paystackChargeSuccess($this->checkout), secrets: ['whsec_old_one', 'whsec_test'])->assertOk();

        $this->assertSame(1, Payment::count());
    }

    public function test_a_wrong_secret_or_a_broken_header_is_refused(): void
    {
        $event = $this->paystackChargeSuccess($this->checkout);
        $body = json_encode($event);

        $this->paystackSignedWebhook($event, secrets: ['whsec_guess'])->assertUnauthorized();

        foreach (['', 't=abc,v1=whk_1:00', 'v1=whk_1:'.hash_hmac('sha512', $body, 'whsec_test'), 't='.time()] as $header) {
            $this->call('POST', '/webhooks/paystack', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PAYSTACK_SIGNATURE' => $header,
            ], content: $body)->assertUnauthorized();
        }

        $this->assertSame(0, WebhookEvent::count());
    }
}
