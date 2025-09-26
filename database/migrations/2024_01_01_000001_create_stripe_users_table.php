<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('stripe_users', function (Blueprint $table) {
            $table->id();
            
            // Default: unsignedBigInteger for normal auto-increment IDs
            // Developers can change this to string() if using UUIDs
            // Instructions: Change to $table->string('user_id') if using UUIDs
            $table->unsignedBigInteger('user_id');
            
            // Stripe customer fields
            $table->string('stripe_customer_id')->unique();
            $table->string('stripe_payment_method_id')->nullable();
            $table->string('default_payment_method')->nullable();
            $table->json('payment_methods')->nullable(); // Store multiple payment methods
            
            // Customer details (synced from Stripe)
            $table->string('customer_email')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone')->nullable();
            $table->json('customer_address')->nullable();
            
            // Status tracking
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            
            $table->timestamps();
            
            // Indexes
            $table->index('user_id');
            $table->index('stripe_customer_id');
            $table->index(['user_id', 'is_active']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stripe_users');
    }
};
