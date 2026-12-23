<?php

namespace App\Console\Commands;

use App\Ledger\Account;
use App\Ledger\Ledger;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Payment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('ledger:check')]
#[Description('Add the ledger up from the start and check it agrees with invoices and payments')]
class CheckLedger extends Command
{
    /**
     * Three things must always be true. If any is not, something wrote money outside the rules,
     * and the scheduler logs it as an error so it is seen the same day.
     */
    public function handle(Ledger $ledger): int
    {
        $problems = [];

        // 1. Every journal balances: its debits equal its credits.
        $unbalanced = LedgerEntry::query()
            ->groupBy('journal_id')
            ->havingRaw('SUM(debit) <> SUM(credit)')
            ->pluck('journal_id');

        foreach ($unbalanced as $journal) {
            $problems[] = "Journal {$journal} does not balance.";
        }

        // 2. What each invoice still owes, added up from the ledger, matches the invoice.
        Invoice::query()->each(function (Invoice $invoice) use ($ledger, &$problems) {
            $owed = $ledger->balance(Account::Receivable, $invoice->currency, $invoice);

            if ($owed !== $invoice->balance()) {
                $problems[] = "Invoice {$invoice->number}: the ledger says {$owed} is owed, the invoice says {$invoice->balance()}.";
            }
        }, 500);

        // 3. Money each provider holds for us, by the ledger, matches the payments recorded.
        foreach (['paystack', 'flutterwave'] as $provider) {
            foreach (Payment::query()->where('provider', $provider)->distinct()->pluck('currency') as $currency) {
                $held = $ledger->balance(Account::clearingFor($provider), $currency);
                $paid = (int) Payment::query()->where('provider', $provider)->where('currency', $currency)->sum('amount');

                if ($held !== $paid) {
                    $problems[] = "{$provider} {$currency}: the ledger holds {$held}, payments add up to {$paid}.";
                }
            }
        }

        if ($problems === []) {
            $this->components->info('The ledger balances and agrees with every invoice and payment.');

            return self::SUCCESS;
        }

        Log::error('The ledger check found problems.', ['problems' => $problems]);

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        return self::FAILURE;
    }
}
