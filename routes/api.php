<?php

use Illuminate\Support\Facades\Route;
use Rsp\StripeSubscriptionManager\Http\Controllers\PlanManagementController;
use Rsp\StripeSubscriptionManager\Http\Controllers\SubscriptionController;
use Rsp\StripeSubscriptionManager\Http\Controllers\WebhookController;

// Plan Management Routes
Route::prefix('api')->middleware('api')->group(function () {
    Route::prefix('plans')->group(function () {
        Route::get('/', [PlanManagementController::class, 'getPlans']);
        Route::post('/', [PlanManagementController::class, 'createPlan']);
    });
});

// Subscription Routes (require authentication)
Route::prefix('api')->middleware(['api', 'auth'])->group(function () {
    Route::prefix('subscriptions')->group(function () {
        // Get available plans for subscription
        Route::get('plans', [SubscriptionController::class, 'getAvailablePlans']);

        // Subscription management
        Route::post('checkout', [SubscriptionController::class, 'createCheckoutSession']);
        Route::get('status', [SubscriptionController::class, 'getSubscriptionStatus']);
        Route::post('cancel', [SubscriptionController::class, 'cancelSubscription']);
        Route::post('resume', [SubscriptionController::class, 'resumeSubscription']);

        // History and payments
        Route::get('history', [SubscriptionController::class, 'getSubscriptionHistory']);
        Route::get('payments', [SubscriptionController::class, 'getPaymentHistory']);

        // Coupon validation
        Route::post('validate-coupon', [SubscriptionController::class, 'validateCoupon']);
    });
});

// Webhook Routes (no authentication required)
Route::prefix('api')->group(function () {
    Route::post('stripe/webhook', [WebhookController::class, 'handleWebhook']);
});
