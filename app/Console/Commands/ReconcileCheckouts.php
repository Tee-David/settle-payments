<?php

namespace App\Console\Commands;

use App\Enums\CheckoutStatus;
use App\Enums\WebhookStatus;
use App\Models\Checkout;
use App\Payments\GatewayManager;
use App\Payments\ProviderException;
use App\Payments\Settlement;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('payments:reconcile {--after=15 : Only checkouts opened at least this many minutes ago} {--within=72 : Only checkouts opened in the last this many hours}')]
#[Description('Ask the providers about checkouts that never heard back, and settle any that were paid')]
class ReconcileCheckouts extends Command
{
    /**
     * Webhooks are the fast path, not the only one. A webhook can be lost to a firewall, a wrong
     * URL, an expired secret or a provider that gave up retrying. This sweep asks the provider
     * directly about every recent checkout that is still pending, and settles a paid one through
     * the same Settlement as a webhook, so the two paths can never record a payment twice.
     */
    public function handle(GatewayManager $gateways, Settlement $settlement): int
    {
        $counts = ['settled' => 0, 'still pending' => 0, 'needs a person' => 0, 'provider unavailable' => 0];

        Checkout::query()
            ->where('status', CheckoutStatus::Pending)
            ->whereNotNull('checkout_url')
            ->whereBetween('created_at', [now()->subHours((int) $this->option('within')), now()->subMinutes((int) $this->option('after'))])
            ->orderBy('id')
            ->each(function (Checkout $checkout) use ($gateways, $settlement, &$counts) {
                try {
                    $transaction = $gateways->get($checkout->provider)->verifyTransaction($checkout->reference);
                } catch (ProviderException $e) {
                    $counts['provider unavailable']++;
                    Log::warning('Could not reconcile a checkout.', ['checkout' => $checkout->reference, 'error' => $e->getMessage()]);

                    return;
                }

                // Not paid yet, or abandoned. Most pending checkouts are people who changed their mind.
                if ($transaction === null || ! $transaction->successful) {
                    $counts['still pending']++;

                    return;
                }

                $result = $settlement->settle($checkout->provider, $checkout->reference, $transaction);

                if ($result->status === WebhookStatus::Unmatched) {
                    $counts['needs a person']++;
                    Log::error('A paid checkout does not match what the provider confirmed.', ['checkout' => $checkout->reference, 'note' => $result->note]);

                    return;
                }

                if ($result->status === WebhookStatus::Processed) {
                    $counts['settled']++;
                    Log::warning('Settled a payment whose webhook never arrived.', ['checkout' => $checkout->reference]);
                }
            });

        $this->components->info(collect($counts)->map(fn (int $n, string $label) => "{$n} {$label}")->implode(', ').'.');

        return $counts['needs a person'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
