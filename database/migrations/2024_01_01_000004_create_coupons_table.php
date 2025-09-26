<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();

            // Coupon identification
            $table->string('code')->unique();
            $table->string('stripe_coupon_id')->unique()->nullable();
            $table->string('name')->nullable();
            $table->text('description')->nullable();

            // Discount details
            $table->enum('type', ['percent', 'fixed']); // percent off or fixed amount off
            $table->decimal('value', 8, 2); // percentage (0-100) or fixed amount
            $table->string('currency', 3)->default('usd'); // only for fixed type

            // Usage limits
            $table->integer('max_redemptions')->nullable(); // null = unlimited
            $table->integer('times_redeemed')->default(0);
            $table->integer('max_redemptions_per_customer')->nullable(); // null = unlimited

            // Validity period
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();

            // Restrictions
            $table->decimal('minimum_amount', 8, 2)->nullable(); // minimum order amount
            $table->json('applicable_plans')->nullable(); // specific plan IDs this coupon applies to
            $table->boolean('first_time_customers_only')->default(false);

            // Status
            $table->boolean('is_active')->default(true);

            // Metadata
            $table->json('metadata')->nullable();

            $table->timestamps();

            // Indexes
            $table->index('code');
            $table->index('stripe_coupon_id');
            $table->index(['is_active', 'valid_from', 'valid_until']);
            $table->index('type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupons');
    }
};
