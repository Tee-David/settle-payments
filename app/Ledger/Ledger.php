<?php

namespace App\Ledger;

use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * A double-entry ledger. Every movement of money is a journal: two or more lines whose debits and
 * credits add up to the same total, written together or not at all. Entries are never changed or
 * deleted; a mistake is put right with a new journal that reverses it. That makes the ledger a
 * history that can always be added up again from the start, which is what the checks in
 * `ledger:check` do.
 */
final class Ledger
{
    /**
     * @param  list<Line>  $lines
     * @return string the journal id
     */
    public function post(string $description, string $currency, array $lines, ?Invoice $invoice = null, ?Payment $payment = null): string
    {
        $debits = array_sum(array_map(fn (Line $line) => $line->debit, $lines));
        $credits = array_sum(array_map(fn (Line $line) => $line->credit, $lines));

        if (count($lines) < 2 || $debits !== $credits) {
            throw new LogicException("Journal \"{$description}\" does not balance: debits {$debits}, credits {$credits}.");
        }

        $journal = (string) Str::ulid();
        $now = now();

        // All lines in one INSERT, inside the caller's transaction when there is one.
        DB::transaction(fn () => LedgerEntry::query()->insert(array_map(fn (Line $line) => [
            'journal_id' => $journal,
            'account' => $line->account->value,
            'invoice_id' => $invoice?->id,
            'payment_id' => $payment?->id,
            'debit' => $line->debit,
            'credit' => $line->credit,
            'currency' => $currency,
            'description' => $description,
            'created_at' => $now,
        ], $lines)));

        return $journal;
    }

    /** Debits minus credits for an account, optionally for one invoice. */
    public function balance(Account $account, string $currency, ?Invoice $invoice = null): int
    {
        $sums = LedgerEntry::query()
            ->where('account', $account->value)
            ->where('currency', $currency)
            ->when($invoice, fn ($query) => $query->where('invoice_id', $invoice?->id))
            ->selectRaw('COALESCE(SUM(debit), 0) AS debits, COALESCE(SUM(credit), 0) AS credits')
            ->first();

        return (int) $sums?->getAttribute('debits') - (int) $sums?->getAttribute('credits');
    }
}
