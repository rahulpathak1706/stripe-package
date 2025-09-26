<?php

namespace Rsp\StripeSubscriptionManager\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Rsp\StripeSubscriptionManager\Models\SubscriptionPlan;
use Rsp\StripeSubscriptionManager\Services\StripeService;

/**
 * Plan Management Controller - Published from stripe-subscription-manager-rsp package
 *
 * This controller provides ready-to-use methods for creating and managing Stripe plans.
 * You can use these methods directly or customize them for your specific needs.
 */
class PlanManagementController extends Controller
{
    protected StripeService $stripeService;

    public function __construct(StripeService $stripeService)
    {
        $this->stripeService = $stripeService;
    }

    /**
     * Create a subscription plan (Stripe + Database)
     *
     * Usage example:
     * POST /your-route with JSON:
     * {
     *   "name": "Premium Monthly",
     *   "amount": 29.99,
     *   "type": "subscription",
     *   "interval": "month"
     * }
     */
    public function createPlan(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'name' => 'required|string',
                'amount' => 'required|numeric|min:0.01',
                'type' => 'required|in:subscription,payment',
                'currency' => 'sometimes|string|size:3',
                'interval' => 'required_if:type,subscription|nullable|in:day,week,month,year',
                'trial_days' => 'sometimes|integer|min:0',
            ]);

            $currency = $data['currency'] ?? 'usd';

            // Step 1: Create in Stripe
            $stripeResponse = $this->stripeService->createPlan(
                $data['name'],
                $data['amount'],
                $currency,
                $data['type'],
                $data['interval'] ?? null
            );

            if (!$stripeResponse['success']) {
                return response()->json([
                    'error' => 'Stripe creation failed',
                    'message' => $stripeResponse['error']
                ], 422);
            }

            // Step 2: Save to database
            $plan = SubscriptionPlan::create([
                'name' => $data['name'],
                'stripe_plan_id' => $stripeResponse['stripe_plan_id'],
                'type' => $data['type'],
                'amount' => $data['amount'],
                'currency' => $currency,
                'interval' => $data['interval'] ?? null,
                'trial_days' => $data['trial_days'] ?? 0,
                'is_active' => true,
            ]);

            return response()->json([
                'success' => true,
                'plan' => $plan,
                'stripe_plan_id' => $stripeResponse['stripe_plan_id']
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Plan creation failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all plans with optional filtering
     *
     * Usage examples:
     * GET /your-route
     * GET /your-route?type=subscription
     * GET /your-route?is_active=true
     */
    public function getPlans(Request $request): JsonResponse
    {
        $query = SubscriptionPlan::query();

        // Filter by type (subscription/payment)
        if ($request->has('type')) {
            $query->where('type', $request->get('type'));
        }

        // Filter by active status
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $plans = $query->orderBy('created_at', 'desc')->get();

        return response()->json([
            'success' => true,
            'plans' => $plans
        ]);
    }

    /**
     * Quick helper method - Create subscription plan
     *
     * You can call this method from other controllers:
     * $controller = new ExampleStripeController(app(StripeService::class));
     * $plan = $controller->quickCreateSubscription('Basic Plan', 9.99, 'month');
     */
    public function quickCreateSubscription(string $name, float $amount, string $interval, string $currency = 'usd', int $trialDays = 0)
    {
        $stripeResponse = $this->stripeService->createPlan($name, $amount, $currency, 'subscription', $interval);

        if (!$stripeResponse['success']) {
            throw new \Exception('Failed to create Stripe plan: ' . $stripeResponse['error']);
        }

        return SubscriptionPlan::create([
            'name' => $name,
            'stripe_plan_id' => $stripeResponse['stripe_plan_id'],
            'type' => 'subscription',
            'amount' => $amount,
            'currency' => $currency,
            'interval' => $interval,
            'trial_days' => $trialDays,
            'is_active' => true,
        ]);
    }

    /**
     * Quick helper method - Create one-time payment plan
     */
    public function quickCreatePayment(string $name, float $amount, string $currency = 'usd')
    {
        $stripeResponse = $this->stripeService->createPlan($name, $amount, $currency, 'payment');

        if (!$stripeResponse['success']) {
            throw new \Exception('Failed to create Stripe plan: ' . $stripeResponse['error']);
        }

        return SubscriptionPlan::create([
            'name' => $name,
            'stripe_plan_id' => $stripeResponse['stripe_plan_id'],
            'type' => 'payment',
            'amount' => $amount,
            'currency' => $currency,
            'is_active' => true,
        ]);
    }

    /**
     * Example: How to use the package models directly
     */
    public function exampleDirectUsage()
    {
        // Get all active subscription plans
        $subscriptionPlans = SubscriptionPlan::active()->subscriptions()->get();

        // Get all payment plans
        $paymentPlans = SubscriptionPlan::payments()->get();

        // Use the StripeService directly
        $stripePlan = $this->stripeService->getPlan('price_1234567890');

        return response()->json([
            'subscription_plans' => $subscriptionPlans,
            'payment_plans' => $paymentPlans,
            'stripe_plan' => $stripePlan
        ]);
    }
}
