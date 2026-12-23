<?php

namespace App\Models;

use App\Enums\CheckoutStatus;
use Database\Factories\CheckoutFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $invoice_id
 * @property string $provider
 * @property string $reference
 * @property int $amount
 * @property string $currency
 * @property CheckoutStatus $status
 * @property string|null $checkout_url
 * @property Carbon|null $completed_at
 */
class Checkout extends Model
{
    /** @use HasFactory<CheckoutFactory> */
    use HasFactory;

    protected $fillable = ['invoice_id', 'provider', 'reference', 'amount', 'currency', 'status', 'checkout_url', 'completed_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => CheckoutStatus::class,
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Starts a checkout for what is still due on the invoice. The amount is worked out here, on the
     * server, and never taken from the request.
     */
    public static function open(Invoice $invoice, string $provider): self
    {
        return self::create([
            'invoice_id' => $invoice->id,
            'provider' => $provider,
            'reference' => $invoice->number.'-'.Str::upper(Str::random(10)),
            'amount' => $invoice->balance(),
            'currency' => $invoice->currency,
            'status' => CheckoutStatus::Pending,
        ]);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
