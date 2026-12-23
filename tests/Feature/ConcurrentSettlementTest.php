<?php

namespace Tests\Feature;

use App\Models\Checkout;
use App\Models\Payment;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real concurrency, not a simulation: separate PHP processes, each with its own database
 * connection, settle the same payment at the same moment. Exactly one may record it.
 *
 * This test commits to the database (other processes cannot see an open test transaction), so it
 * rebuilds the schema before and after instead of using RefreshDatabase.
 */
class ConcurrentSettlementTest extends TestCase
{
    private const WORKERS = 8;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        $this->artisan('migrate:fresh')->assertSuccessful();

        parent::tearDown();
    }

    public function test_eight_processes_settling_one_payment_record_it_once(): void
    {
        $checkout = Checkout::factory()->create();
        $startAt = microtime(true) + 2; // time for every process to boot first

        $workers = collect(range(1, self::WORKERS))->map(function () use ($checkout, $startAt) {
            $process = new Process([PHP_BINARY, base_path('tests/Concurrency/settle-worker.php'), $checkout->reference, (string) $checkout->amount, (string) $startAt]);
            $process->setTimeout(30)->start();

            return $process;
        });

        $outcomes = $workers->map(function (Process $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return trim($process->getOutput());
        })->countBy()->sortKeys()->all();

        $this->assertSame(['duplicate' => self::WORKERS - 1, 'processed' => 1], $outcomes);
        $this->assertSame(1, Payment::count());
        $this->assertSame($checkout->amount, $checkout->invoice->fresh()->amount_paid);
        $this->artisan('ledger:check')->assertSuccessful();
    }
}
