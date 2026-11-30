<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W1: a carpool plan purchase is saved before checkout, like a driver wallet top-up (`wallet_topups`), so the
 * app's verify call, the Razorpay webhook and the payments:reconcile-pending sweeper can all settle it. The price
 * and days are copied at order time, so editing the plan later never changes what was paid for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carpool_plan_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('subscription_plan_id')->nullable()->constrained('subscription_plans')->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained('cities')->nullOnDelete();
            $table->decimal('amount', 10, 2);
            $table->unsignedInteger('days_count');
            $table->string('currency', 3)->default('INR');
            $table->string('status', 16)->default('PENDING');
            $table->string('razorpay_order_id', 64)->nullable()->unique();
            $table->string('razorpay_payment_id', 64)->nullable()->unique();
            $table->foreignId('driver_subscription_id')->nullable()->constrained('driver_subscriptions')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carpool_plan_orders');
    }
};
