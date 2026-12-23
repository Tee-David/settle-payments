<?php

namespace Tests\Feature;

use App\Ledger\Account;
use App\Ledger\Ledger;
use App\Ledger\Line;
use App\Models\Checkout;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Tests\Concerns\SendsWebhooks;
use Tests\TestCase;

class LedgerTest extends TestCase
{
    use RefreshDatabase, SendsWebhooks;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->ledger = app(Ledger::class);
    }

    public function test_raising_an_invoice_posts_a_balanced_journal(): void
    {
        $invoice = Invoice::factory()->create(['amount_due' => 2_500_000]);

        $this->assertSame(2_500_000, $this->ledger->balance(Account::Receivable, 'NGN', $invoice));
        $this->assertSame(-2_500_000, $this->ledger->balance(Account::Revenue, 'NGN'));
        $this->artisan('ledger:check')->assertSuccessful();
    }

    public function test_a_settled_payment_moves_the_money_from_receivable_to_the_provider(): void
    {
        $checkout = Checkout::factory()->create();
        $this->fakePaystackVerify($checkout);

        $this->paystackWebhook($this->paystackChargeSuccess($checkout))->assertOk();

        $this->assertSame(0, $this->ledger->balance(Account::Receivable, 'NGN', $checkout->invoice));
        $this->assertSame(2_500_000, $this->ledger->balance(Account::PaystackClearing, 'NGN'));
        $this->artisan('ledger:check')->assertSuccessful();
    }

    public function test_an_overpayment_is_held_as_customer_credit(): void
    {
        $invoice = Invoice::factory()->create(['amount_due' => 500_000]);
        $first = Checkout::open($invoice, 'paystack');
        $second = Checkout::open($invoice, 'paystack');
        $this->fakePaystackVerify($first);
        $this->fakePaystackVerify($second);

        $this->paystackWebhook($this->paystackChargeSuccess($first))->assertOk();
        $this->paystackWebhook($this->paystackChargeSuccess($second))->assertOk();

        $this->assertSame(0, $this->ledger->balance(Account::Receivable, 'NGN', $invoice));
        $this->assertSame(-500_000, $this->ledger->balance(Account::CustomerCredit, 'NGN', $invoice));
        $this->assertSame(1_000_000, $this->ledger->balance(Account::PaystackClearing, 'NGN'));
        $this->artisan('ledger:check')->assertSuccessful();
    }

    public function test_a_journal_that_does_not_balance_is_refused_and_nothing_is_written(): void
    {
        $before = LedgerEntry::count();

        $this->expectException(LogicException::class);

        try {
            $this->ledger->post('Broken', 'NGN', [
                Line::debit(Account::Receivable, 1000),
                Line::credit(Account::Revenue, 999),
            ]);
        } finally {
            $this->assertSame($before, LedgerEntry::count());
        }
    }

    public function test_the_database_refuses_to_change_or_delete_ledger_history(): void
    {
        Invoice::factory()->create();

        foreach ([
            fn () => DB::table('ledger_entries')->update(['debit' => 1]),
            fn () => DB::table('ledger_entries')->delete(),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('The database allowed a change to ledger history.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $this->expectException(LogicException::class);
        LedgerEntry::query()->firstOrFail()->delete();
    }

    public function test_the_check_finds_an_invoice_that_disagrees_with_the_ledger(): void
    {
        $invoice = Invoice::factory()->create();
        // Someone marks the invoice paid by hand, with no payment behind it.
        $invoice->forceFill(['amount_paid' => $invoice->amount_due])->save();

        $this->artisan('ledger:check')->assertFailed();
    }
}
