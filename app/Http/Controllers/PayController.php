<?php

namespace App\Http\Controllers;

use App\Enums\CheckoutStatus;
use App\Models\Checkout;
use App\Models\Invoice;
use App\Payments\GatewayManager;
use App\Payments\ProviderException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

/**
 * GET /pay/{invoice}/{provider}, from a signed pay link. Opens a checkout for what is still due
 * and sends the payer to the provider's own page. No card details ever reach this app.
 */
class PayController extends Controller
{
    public function __invoke(Invoice $invoice, string $provider, GatewayManager $gateways): RedirectResponse
    {
        abort_unless($invoice->isPayable(), 409, 'This invoice has nothing left to pay.');

        $gateway = $gateways->get($provider);
        $checkout = Checkout::open($invoice, $gateway->name());

        try {
            $url = $gateway->startCheckout($checkout, $invoice, route('pay.return'));
        } catch (ProviderException $e) {
            $checkout->update(['status' => CheckoutStatus::Failed]);
            Log::warning('Could not open a checkout page.', ['checkout' => $checkout->reference, 'error' => $e->getMessage()]);

            abort(502, 'The payment page did not open. Please try again in a minute.');
        }

        $checkout->update(['checkout_url' => $url]);

        return redirect()->away($url);
    }
}
