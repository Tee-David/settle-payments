<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->char('journal_id', 26)->index();
            $table->string('account', 32);
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            // One side is always zero. Whole minor units, like every other money column.
            $table->unsignedBigInteger('debit')->default(0);
            $table->unsignedBigInteger('credit')->default(0);
            $table->char('currency', 3);
            $table->string('description');
            $table->timestamp('created_at');

            $table->index(['account', 'currency']);
            $table->index(['invoice_id', 'account']);
        });

        // Append-only, enforced by the database itself, so that no script, console session or
        // future bug can quietly rewrite money history. Corrections are new reversing journals.
        if (DB::getDriverName() === 'mysql') {
            foreach (['UPDATE', 'DELETE'] as $action) {
                DB::unprepared(sprintf(
                    "CREATE TRIGGER ledger_entries_no_%s BEFORE %s ON ledger_entries FOR EACH ROW
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_entries is append-only'",
                    strtolower($action),
                    $action,
                ));
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_no_delete');
        }

        Schema::dropIfExists('ledger_entries');
    }
};
