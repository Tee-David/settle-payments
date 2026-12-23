<?php

namespace App\Models;

use App\Enums\WebhookStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $provider
 * @property string $event_type
 * @property string|null $reference
 * @property string $payload_hash
 * @property array<string, mixed> $payload
 * @property WebhookStatus $status
 * @property string|null $note
 * @property int $attempts
 * @property int|null $payment_id
 * @property Carbon|null $processed_at
 */
class WebhookEvent extends Model
{
    use MassPrunable;

    protected $fillable = ['provider', 'event_type', 'reference', 'payload_hash', 'payload'];

    protected $attributes = ['status' => 'received', 'attempts' => 0];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'status' => WebhookStatus::class,
            'attempts' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    public function finish(WebhookStatus $status, ?string $note = null, ?Payment $payment = null): void
    {
        $this->forceFill([
            'status' => $status,
            'note' => $note,
            'payment_id' => $payment?->id,
            'processed_at' => now(),
        ])->save();
    }

    /**
     * Payloads hold customer details, so settled and ignored events are not kept for ever.
     * Unmatched and failed events stay until a person has dealt with them.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereIn('status', [WebhookStatus::Processed, WebhookStatus::Duplicate, WebhookStatus::Ignored])
            ->where('created_at', '<', now()->subDays(config('payments.webhooks.keep_days')));
    }
}
