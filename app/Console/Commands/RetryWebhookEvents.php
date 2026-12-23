<?php

namespace App\Console\Commands;

use App\Enums\WebhookStatus;
use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('webhooks:retry {--failed : Also retry events that used up every attempt} {--older-than=10 : Only events stored at least this many minutes ago}')]
#[Description('Queue again any webhook events that were stored but never settled')]
class RetryWebhookEvents extends Command
{
    /**
     * An event can be stuck in "received" if its job was lost, for example when a worker was
     * killed mid-job or the queue was down. The scheduler runs this every ten minutes for those.
     * Failed events are only retried when someone asks, after fixing the cause.
     */
    public function handle(): int
    {
        $statuses = $this->option('failed')
            ? [WebhookStatus::Received, WebhookStatus::Failed]
            : [WebhookStatus::Received];

        $count = 0;

        WebhookEvent::query()
            ->whereIn('status', $statuses)
            ->where('created_at', '<=', now()->subMinutes((int) $this->option('older-than')))
            ->orderBy('id')
            ->each(function (WebhookEvent $event) use (&$count) {
                ProcessWebhookEvent::dispatch($event);
                $count++;
            });

        $this->components->info("Queued {$count} webhook event(s) again.");

        return self::SUCCESS;
    }
}
