<?php

namespace App\Ledger;

/**
 * The accounts money moves between. Each journal debits some and credits others by the same total.
 */
enum Account: string
{
    /** What customers owe on open invoices. Debited when an invoice is raised. */
    case Receivable = 'receivable';

    /** What the business has earned. Credited when an invoice is raised. */
    case Revenue = 'revenue';

    /** Money the provider has collected and will pay out to the business's bank. */
    case PaystackClearing = 'clearing:paystack';
    case FlutterwaveClearing = 'clearing:flutterwave';

    /** Money paid beyond what an invoice asked for. Owed back to the customer as a refund or a credit. */
    case CustomerCredit = 'customer_credit';

    public static function clearingFor(string $provider): self
    {
        return self::from('clearing:'.$provider);
    }
}
