<?php

namespace App\Payments;

use App\Enums\CheckoutStatus;
use App\Enums\InvoiceStatus;
use App\Ledger\Account;
use App\Ledger\Ledger;
use App\Ledger\Line;
use App\Models\Checkout;
use App\Models\Invoice;
use App\Models\Payment;
use App\Notifications\PaymentReceived;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Records a payment against its invoice, once, and only when the provider's own answer matches
 * the checkout we opened. Every way a payment can arrive ends here, so the rules live in one place.
 *
 * Nothing is recorded when the provider's answer disagrees with the checkout (amount, currency,
 * reference or status). Those cases come back as "unmatched" for a person to look at, because
 * guessing with money is how books go wrong quietly.
 */
final class Settlement
{
    public function __construct(private readonly Ledger $ledger) {}

    public function settle(string $provider, string $reference, ?VerifiedTransaction $transaction): SettlementResult
    {
        $checkout = Checkout::query()->where('provider', $provider)->where('reference', $reference)->first();

        if (! $checkout) {
            return SettlementResult::unmatched("No {$provider} checkout has the reference {$reference}.");
        }

        if ($transaction === null || $problem = $this->mismatch($checkout, $transaction)) {
            return SettlementResult::unmatched($problem ?? "{$provider} has no transaction with this reference.");
        }

        try {
            return DB::transaction(fn () => $this->record($checkout, $transaction));
        } catch (UniqueConstraintViolationException $e) {
            // Another worker recorded this reference between our check and our insert. The unique
            // index stopped the second row; the first one is the payment.
            return SettlementResult::alreadyRecorded($this->findPayment($checkout) ?? throw $e);
        }
    }

    private function mismatch(Checkout $checkout, VerifiedTransaction $transaction): ?string
    {
        return match (true) {
            ! $transaction->successful => "{$checkout->provider} does not report this transaction as successful.",
            $transaction->reference !== $checkout->reference => "{$checkout->provider} answered about a different reference ({$transaction->reference}).",
            $transaction->currency !== $checkout->currency => "Paid in {$transaction->currency}, but the checkout was in {$checkout->currency}. Nothing was recorded.",
            $transaction->amount !== $checkout->amount => sprintf(
                '%s confirmed %s, but the checkout was for %s. Nothing was recorded.',
                $checkout->provider,
                Money::format($transaction->amount, $transaction->currency),
                Money::format($checkout->amount, $checkout->currency),
            ),
            default => null,
        };
    }

    private function record(Checkout $checkout, VerifiedTransaction $transaction): SettlementResult
    {
        // Lock the invoice row. A second worker settling a payment for the same invoice waits
        // here until this transaction commits, then finds the payment below.
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($checkout->invoice_id);

        if ($existing = $this->findPayment($checkout)) {
            return SettlementResult::alreadyRecorded($existing);
        }

        $payment = Payment::create([
            'invoice_id' => $invoice->id,
            'checkout_id' => $checkout->id,
            'provider' => $checkout->provider,
            'provider_reference' => $checkout->reference,
            'provider_transaction_id' => $transaction->transactionId,
            'amount' => $transaction->amount,
            'currency' => $transaction->currency,
            'channel' => $transaction->channel,
            'paid_at' => $transaction->paidAt ?? now(),
        ]);

        // Two pay links for one invoice can both be paid. The money is real, so all of it is
        // recorded: what the invoice still owed clears the receivable, and the rest is held as a
        // credit owed back to the customer until someone decides on a refund.
        $applied = min($payment->amount, $invoice->balance());
        $excess = $payment->amount - $applied;

        $this->ledger->post(
            "Payment {$payment->provider_reference} on invoice {$invoice->number}",
            $payment->currency,
            array_values(array_filter([
                Line::debit(Account::clearingFor($payment->provider), $payment->amount),
                $applied > 0 ? Line::credit(Account::Receivable, $applied) : null,
                $excess > 0 ? Line::credit(Account::CustomerCredit, $excess) : null,
            ])),
            $invoice,
            $payment,
        );

        $invoice->amount_paid += $payment->amount;

        if ($invoice->amount_paid >= $invoice->amount_due && $invoice->status === InvoiceStatus::Open) {
            $invoice->status = InvoiceStatus::Paid;
            $invoice->paid_at = now();
        }

        $invoice->save();
        $checkout->update(['status' => CheckoutStatus::Completed, 'completed_at' => now()]);

        // Queued only once this transaction commits (see PaymentReceived), so a rollback never
        // sends a receipt for money that was not recorded.
        Notification::route('mail', [$invoice->customer_email => $invoice->customer_name])
            ->notify(new PaymentReceived($payment));

        return SettlementResult::recorded($payment, $excess > 0
            ? 'Invoice overpaid by '.Money::format($excess, $invoice->currency).', held as customer credit. Decide on a refund or a credit.'
            : null);
    }

    private function findPayment(Checkout $checkout): ?Payment
    {
        return Payment::query()
            ->where('provider', $checkout->provider)
            ->where('provider_reference', $checkout->reference)
            ->first();
    }
}
