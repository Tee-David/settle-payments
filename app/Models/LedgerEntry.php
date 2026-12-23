<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One line of a ledger journal. Written only through App\Ledger\Ledger, never changed.
 *
 * @property int $id
 * @property string $journal_id
 * @property string $account
 * @property int|null $invoice_id
 * @property int|null $payment_id
 * @property int $debit
 * @property int $credit
 * @property string $currency
 * @property string $description
 */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['debit' => 'integer', 'credit' => 'integer'];
    }

    protected static function booted(): void
    {
        // The database refuses these too; this makes the mistake obvious in code first.
        static::updating(fn () => throw new LogicException('Ledger entries are never changed. Post a reversing journal.'));
        static::deleting(fn () => throw new LogicException('Ledger entries are never deleted. Post a reversing journal.'));
    }
}
