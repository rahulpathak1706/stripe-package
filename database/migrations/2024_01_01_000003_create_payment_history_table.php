<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_history', function (Blueprint $table) {
            $table->id();

            // User and subscription references
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('user_subscription_id')->nullable();
            $table->unsignedBigInteger('subscription_plan_id')->nullable();

            // Stripe payment details
            $table->string('stripe_payment_intent_id')->unique();
            $table->string('stripe_customer_id');
            $table->string('stripe_subscription_id')->nullable();
            $table->string('stripe_invoice_id')->nullable();
            $table->string('stripe_charge_id')->nullable();

            // Payment information
            $table->enum('type', ['subscription', 'one_time', 'refund', 'partial_refund']);
            $table->enum('status', ['succeeded', 'pending', 'failed', 'canceled', 'refunded', 'partially_refunded']);

            // Financial details
            $table->decimal('amount', 10, 2);
            $table->decimal('amount_refunded', 10, 2)->default(0);
            $table->string('currency', 3)->default('usd');
            $table->decimal('fee_amount', 8, 2)->nullable(); // Stripe fees
            $table->decimal('net_amount', 10, 2)->nullable(); // Amount after fees

            // Payment method
            $table->string('payment_method_type')->nullable(); // card, bank_transfer, etc.
            $table->string('payment_method_id')->nullable();
            $table->json('payment_method_details')->nullable(); // last4, brand, etc.

            // Coupon and discount information
            $table->string('coupon_code')->nullable();
            $table->decimal('discount_amount', 8, 2)->nullable();
            $table->string('discount_type')->nullable(); // percent, fixed

            // Dates
            $table->timestamp('payment_date');
            $table->timestamp('current_period_start');
            $table->timestamp('current_period_end');
            $table->timestamp('next_payment_date')->nullable();
            $table->timestamp('refunded_at')->nullable();

            // Additional information
            $table->string('description')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('metadata')->nullable();

            $table->timestamps();

            // Indexes
            $table->index('user_id');
            $table->index('user_subscription_id');
            $table->index('stripe_payment_intent_id');
            $table->index('stripe_customer_id');
            $table->index(['user_id', 'status']);
            $table->index(['type', 'status']);
            $table->index('payment_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_history');
    }
};
