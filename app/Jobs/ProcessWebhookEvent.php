<?php

namespace App\Jobs;

use App\Enums\WebhookStatus;
use App\Models\WebhookEvent;
use App\Notifications\PaymentReceived;
use App\Payments\GatewayManager;
use App\Payments\Settlement;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Settles one stored webhook event: asks the provider about the transaction, then hands the
 * answer to Settlement. If the provider cannot be reached the job throws, and the queue tries
 * again later with the backoff below.
 */
class ProcessWebhookEvent implements ShouldQueue
{
    use Queueable;

    /** About 80 minutes of retries in all, which covers most provider outages. */
    public int $tries = 6;

    /** An event pruned while its job waited has nothing left to settle. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public WebhookEvent $event)
    {
        $this->onQueue('webhooks');
    }

    /** @return list<int> seconds to wait before each retry */
    public function backoff(): array
    {
        return [10, 60, 300, 900, 3600];
    }

    /**
     * One worker per event at a time. A copy picked up while another worker holds the event is
     * dropped, because that worker will finish it. The lock expires if a worker dies mid-job.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->event->id))->dontRelease()->expireAfter(120)];
    }

    public function handle(GatewayManager $gateways, Settlement $settlement): void
    {
        $event = $this->event->fresh();

        if (! $event || $event->status->isFinal()) {
            return;
        }

        $event->increment('attempts');
        $gateway = $gateways->get($event->provider);
        $parsed = $gateway->parseEvent($event->payload);

        if (! $parsed->isSuccessfulCharge || $parsed->reference === null) {
            $event->finish(WebhookStatus::Ignored, "Nothing to settle for a {$parsed->type} event.");

            return;
        }

        // The webhook body is never trusted for the amount. Ask the provider directly.
        $transaction = $gateway->verifyTransaction($parsed->reference);
        $result = $settlement->settle($event->provider, $parsed->reference, $transaction);

        $event->finish($result->status, $result->note, $result->payment);

        if ($result->status === WebhookStatus::Processed) {
            $invoice = $result->payment->invoice;
            Notification::route('mail', [$invoice->customer_email => $invoice->customer_name])
                ->notify(new PaymentReceived($result->payment));
        }
    }

    /** Every retry failed. The event stays visible as failed until `webhooks:retry --failed`. */
    public function failed(?Throwable $exception): void
    {
        $this->event->fresh()?->finish(WebhookStatus::Failed, mb_substr($exception?->getMessage() ?? 'Failed.', 0, 1000));
    }
}
