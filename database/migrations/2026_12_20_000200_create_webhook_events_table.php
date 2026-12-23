<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every webhook that passed its signature check, and what became of it. This is the record to
     * read when a payer says "I paid" and the invoice says otherwise.
     */
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 16);
            $table->string('event_type', 64);
            $table->string('reference', 64)->nullable()->index();
            $table->char('payload_hash', 64);
            $table->json('payload');
            $table->string('status', 16)->default('received');
            $table->text('note')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            // A provider that sends the very same delivery again is recognised, not processed twice.
            $table->unique(['provider', 'payload_hash']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
