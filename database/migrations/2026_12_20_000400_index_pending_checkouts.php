<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** For payments:reconcile, which looks for recent checkouts that are still pending. */
    public function up(): void
    {
        Schema::table('checkouts', function (Blueprint $table) {
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('checkouts', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
        });
    }
};
