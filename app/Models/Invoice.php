<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Ledger\Account;
use App\Ledger\Ledger;
use App\Ledger\Line;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $number
 * @property string $customer_name
 * @property string $customer_email
 * @property string $currency
 * @property int $amount_due
 * @property int $amount_paid
 * @property InvoiceStatus $status
 * @property Carbon|null $paid_at
 */
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    protected $fillable = ['customer_name', 'customer_email', 'currency', 'amount_due'];

    protected $attributes = ['amount_paid' => 0, 'status' => 'open'];

    protected function casts(): array
    {
        return [
            'amount_due' => 'integer',
            'amount_paid' => 'integer',
            'status' => InvoiceStatus::class,
            'paid_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Invoice $invoice) {
            $invoice->number ??= 'INV-'.now()->format('ymd').'-'.Str::upper(Str::random(6));
        });

        // Raising an invoice is the first journal in its life: the customer now owes the amount.
        static::created(function (Invoice $invoice) {
            app(Ledger::class)->post("Invoice {$invoice->number} raised", $invoice->currency, [
                Line::debit(Account::Receivable, $invoice->amount_due),
                Line::credit(Account::Revenue, $invoice->amount_due),
            ], $invoice);
        });
    }

    /** What is still owed, in minor units. Never negative, even after an overpayment. */
    public function balance(): int
    {
        return max(0, $this->amount_due - $this->amount_paid);
    }

    public function isPayable(): bool
    {
        return $this->status === InvoiceStatus::Open && $this->balance() > 0;
    }

    /** @return HasMany<Checkout, $this> */
    public function checkouts(): HasMany
    {
        return $this->hasMany(Checkout::class);
    }

    public function getRouteKeyName(): string
    {
        return 'number';
    }
}
