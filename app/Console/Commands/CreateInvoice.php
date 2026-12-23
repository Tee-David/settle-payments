<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Payments\Money;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

#[Signature('invoices:create {email : The customer\'s email address} {amount : The amount in major units, such as 25000 or 25000.50} {--name= : The customer\'s name} {--currency=NGN : NGN or USD}')]
#[Description('Raise an invoice and print a signed pay link for each provider')]
class CreateInvoice extends Command
{
    public function handle(): int
    {
        $input = [
            'email' => $this->argument('email'),
            'name' => $this->option('name') ?: $this->argument('email'),
            'currency' => strtoupper((string) $this->option('currency')),
        ];

        $validator = Validator::make($input, [
            'email' => ['required', 'email'],
            'name' => ['required', 'string', 'max:255'],
            'currency' => ['required', 'in:'.implode(',', config('payments.currencies'))],
        ]);

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            $amount = Money::fromMajor((string) $this->argument('amount'));
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($amount < 100) {
            $this->components->error('The amount must be at least 1.00.');

            return self::FAILURE;
        }

        // The invoice and its first ledger journal are written together or not at all.
        $invoice = DB::transaction(fn () => Invoice::create([
            'customer_email' => $input['email'],
            'customer_name' => $input['name'],
            'currency' => $input['currency'],
            'amount_due' => $amount,
        ]));

        $this->components->info("Invoice {$invoice->number} for ".Money::format($amount, $invoice->currency));

        foreach (['paystack', 'flutterwave'] as $provider) {
            $link = URL::temporarySignedRoute('pay', now()->addDays(config('payments.pay_link_days')), [$invoice, $provider]);
            $this->components->twoColumnDetail(ucfirst($provider), $link);
        }

        return self::SUCCESS;
    }
}
