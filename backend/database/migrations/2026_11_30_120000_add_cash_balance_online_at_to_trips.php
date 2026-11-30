<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Set when the driver of a cash ride taps "Customer will pay online": only
 * then may the rider pay the cash balance in the app.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('trips', fn (Blueprint $table) => $table->timestamp('cash_balance_online_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('trips', fn (Blueprint $table) => $table->dropColumn('cash_balance_online_at'));
    }
};
