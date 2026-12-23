<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('checkout_id')->constrained()->restrictOnDelete();
            $table->string('provider', 16);
            $table->string('provider_reference', 64);
            $table->string('provider_transaction_id', 64)->nullable();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('channel', 32)->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();

            // The last line of defence against recording one payment twice. The settlement code
            // checks first, under a row lock; this index holds even if that code is ever wrong.
            $table->unique(['provider', 'provider_reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
