<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('stripe_plan_id')->unique();
            $table->enum('type', ['subscription', 'payment']);
            $table->decimal('amount', 8, 2);
            $table->string('currency', 3)->default('usd');
            $table->string('interval')->nullable();
            $table->integer('trial_days')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'is_active']);
            $table->index('stripe_plan_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');
    }
};
