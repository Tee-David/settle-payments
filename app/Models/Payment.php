<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One confirmed payment. Rows are only ever made by App\Payments\Settlement.
 *
 * @property int $id
 * @property int $invoice_id
 * @property int $checkout_id
 * @property string $provider
 * @property string $provider_reference
 * @property string|null $provider_transaction_id
 * @property int $amount
 * @property string $currency
 * @property string|null $channel
 * @property Carbon $paid_at
 */
class Payment extends Model
{
    protected $fillable = [
        'invoice_id', 'checkout_id', 'provider', 'provider_reference', 'provider_transaction_id',
        'amount', 'currency', 'channel', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
