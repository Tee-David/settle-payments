<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Payments\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The receipt. Queued on its own, so a slow or failing mail server can never hold up or undo the
 * settlement that came before it.
 */
class PaymentReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Payment $payment)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invoice = $this->payment->invoice()->firstOrFail();

        return (new MailMessage)
            ->subject("Receipt for invoice {$invoice->number}")
            ->greeting("Hello {$invoice->customer_name},")
            ->line('We have received your payment of '.Money::format($this->payment->amount, $this->payment->currency).'.')
            ->line("Invoice: {$invoice->number}")
            ->line("Reference: {$this->payment->provider_reference}")
            ->line($invoice->balance() > 0
                ? 'Still due: '.Money::format($invoice->balance(), $invoice->currency).'.'
                : 'This invoice is now paid in full. Thank you.');
    }
}
