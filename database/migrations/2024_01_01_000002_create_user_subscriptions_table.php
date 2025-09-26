<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_subscriptions', function (Blueprint $table) {
            $table->id();

            // User and plan references
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('subscription_plan_id');

            // Stripe subscription details
            $table->string('stripe_subscription_id')->unique();
            $table->string('stripe_customer_id');
            $table->string('stripe_payment_method_id')->nullable();

            // Subscription status
            $table->enum('status', ['active', 'canceled', 'past_due', 'unpaid', 'trialing', 'incomplete', 'incomplete_expired'])->default('active');

            // Dates
            $table->timestamp('purchased_at');
            $table->timestamp('trial_start_date')->nullable();
            $table->timestamp('trial_end_date')->nullable();
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->timestamp('next_payment_date')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            // Financial details
            $table->decimal('amount', 8, 2);
            $table->string('currency', 3)->default('usd');
            $table->string('interval'); // month, year, etc.

            // Coupon information
            $table->string('coupon_code')->nullable();
            $table->decimal('discount_amount', 8, 2)->nullable();
            $table->string('discount_type')->nullable(); // percent, fixed

            // Metadata
            $table->json('metadata')->nullable();
            $table->timestamp('last_synced_at')->nullable();

            $table->timestamps();

            // Indexes
            $table->index('user_id');
            $table->index('subscription_plan_id');
            $table->index('stripe_subscription_id');
            $table->index(['user_id', 'status']);
            $table->index('status');
            $table->index('next_payment_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_subscriptions');
    }
};
