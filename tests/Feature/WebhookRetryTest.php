<?php

namespace Tests\Feature;

use App\Enums\WebhookStatus;
use App\Jobs\ProcessWebhookEvent;
use App\Models\Checkout;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Payments\ProviderUnavailable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\SendsWebhooks;
use Tests\TestCase;

class WebhookRetryTest extends TestCase
{
    use RefreshDatabase, SendsWebhooks;

    private Checkout $checkout;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->checkout = Checkout::factory()->create();
    }

    public function test_the_webhook_is_answered_at_once_and_settled_on_the_webhooks_queue(): void
    {
        Queue::fake();

        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();

        $this->assertSame(WebhookStatus::Received, WebhookEvent::sole()->status);
        Queue::assertPushedOn('webhooks', ProcessWebhookEvent::class);
        Http::assertNothingSent();
    }

    public function test_when_paystack_is_down_the_job_throws_so_the_queue_tries_again(): void
    {
        Queue::fake();
        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();
        $event = WebhookEvent::sole();
        Http::fake(["api.paystack.co/transaction/verify/{$this->checkout->reference}" => Http::sequence()
            ->push('Bad gateway', 502)
            ->push(['status' => true, 'data' => [
                'status' => 'success',
                'reference' => $this->checkout->reference,
                'amount' => $this->checkout->amount,
                'currency' => 'NGN',
            ]]),
        ]);

        try {
            $this->app->call([new ProcessWebhookEvent($event), 'handle']);
            $this->fail('The job should have thrown.');
        } catch (ProviderUnavailable) {
            // Expected: the queue will retry with the backoff.
        }

        $event->refresh();
        $this->assertSame(WebhookStatus::Received, $event->status);
        $this->assertSame(1, $event->attempts);
        $this->assertSame(0, Payment::count());

        // Paystack is back; the next attempt settles it.
        $this->app->call([new ProcessWebhookEvent($event), 'handle']);

        $this->assertSame(WebhookStatus::Processed, $event->fresh()->status);
        $this->assertSame(1, Payment::count());
    }

    public function test_after_the_last_retry_the_event_is_marked_failed_with_the_reason(): void
    {
        Queue::fake();
        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();
        $event = WebhookEvent::sole();

        (new ProcessWebhookEvent($event))->failed(new RuntimeException('Paystack is not available right now: HTTP 502'));

        $event->refresh();
        $this->assertSame(WebhookStatus::Failed, $event->status);
        $this->assertSame('Paystack is not available right now: HTTP 502', $event->note);
    }

    public function test_the_retry_command_queues_stuck_events_and_failed_ones_only_when_asked(): void
    {
        Queue::fake();
        $stuck = $this->storedEvent('stuck', WebhookStatus::Received, minutesAgo: 30);
        $failed = $this->storedEvent('failed', WebhookStatus::Failed, minutesAgo: 30);
        $this->storedEvent('fresh', WebhookStatus::Received, minutesAgo: 1);
        $this->storedEvent('done', WebhookStatus::Processed, minutesAgo: 30);

        $this->artisan('webhooks:retry')->assertSuccessful();
        Queue::assertPushed(ProcessWebhookEvent::class, 1);
        Queue::assertPushed(ProcessWebhookEvent::class, fn ($job) => $job->event->is($stuck));

        $this->artisan('webhooks:retry --failed')->assertSuccessful();
        Queue::assertPushed(ProcessWebhookEvent::class, fn ($job) => $job->event->is($failed));
        Queue::assertPushed(ProcessWebhookEvent::class, 3);
    }

    public function test_a_finished_event_is_not_settled_again_by_a_late_copy_of_its_job(): void
    {
        $this->fakePaystackVerify($this->checkout);
        $this->paystackWebhook($this->paystackChargeSuccess($this->checkout))->assertOk();
        $event = WebhookEvent::sole();

        $this->app->call([new ProcessWebhookEvent($event), 'handle']);

        $this->assertSame(WebhookStatus::Processed, $event->fresh()->status);
        $this->assertSame(1, $event->fresh()->attempts);
        Http::assertSentCount(1);
    }

    public function test_the_database_itself_refuses_a_second_payment_for_one_reference(): void
    {
        $row = [
            'invoice_id' => $this->checkout->invoice_id,
            'checkout_id' => $this->checkout->id,
            'provider' => 'paystack',
            'provider_reference' => $this->checkout->reference,
            'amount' => $this->checkout->amount,
            'currency' => 'NGN',
            'paid_at' => now(),
        ];
        Payment::create($row);

        $this->expectException(UniqueConstraintViolationException::class);

        Payment::create($row);
    }

    private function storedEvent(string $name, WebhookStatus $status, int $minutesAgo): WebhookEvent
    {
        $event = WebhookEvent::create([
            'provider' => 'paystack',
            'event_type' => 'charge.success',
            'reference' => $this->checkout->reference,
            'payload_hash' => hash('sha256', $name),
            'payload' => $this->paystackChargeSuccess($this->checkout),
        ]);
        $event->forceFill(['status' => $status, 'created_at' => now()->subMinutes($minutesAgo)])->save();

        return $event;
    }
}
