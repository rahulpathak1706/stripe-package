<?php

namespace Rsp\StripeSubscriptionManager\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Rsp\StripeSubscriptionManager\Services\SubscriptionService;
use Rsp\StripeSubscriptionManager\Models\SubscriptionPlan;
use Rsp\StripeSubscriptionManager\Models\UserSubscription;
use Rsp\StripeSubscriptionManager\Models\Coupon;
use Illuminate\Support\Facades\Auth;

class SubscriptionController extends Controller
{
    protected SubscriptionService $subscriptionService;

    public function __construct(SubscriptionService $subscriptionService)
    {
        $this->subscriptionService = $subscriptionService;
    }

    /**
     * Create checkout session for subscription purchase
     *
     * POST /api/subscriptions/checkout
     * {
     *   "plan_id": 1,
     *   "coupon_code": "SAVE20", // optional
     *   "success_url": "https://yoursite.com/success", // optional
     *   "cancel_url": "https://yoursite.com/cancel" // optional
     * }
     */
    public function createCheckoutSession(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not authenticated'
                ], 401);
            }

            $data = $request->validate([
                'plan_id' => 'required|integer|exists:subscription_plans,id',
                'coupon_code' => 'sometimes|string',
                'success_url' => 'sometimes|url',
                'cancel_url' => 'sometimes|url',
            ]);

            // Check if user can purchase subscription
            $canPurchase = $this->subscriptionService->canUserPurchaseSubscription($user);
            if (!$canPurchase['success']) {
                return response()->json($canPurchase, 422);
            }

            // Create checkout session
            $result = $this->subscriptionService->createCheckoutSession(
                $user,
                $data['plan_id'],
                [
                    'coupon_code' => $data['coupon_code'] ?? null,
                    'success_url' => $data['success_url'] ?? null,
                    'cancel_url' => $data['cancel_url'] ?? null,
                ]
            );

            if (!$result['success']) {
                return response()->json($result, 422);
            }

            return response()->json([
                'success' => true,
                'session_id' => $result['session_id'],
                'session_url' => $result['session_url'],
                'message' => 'Checkout session created successfully'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create checkout session',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get user's subscription status
     *
     * GET /api/subscriptions/status
     */
    public function getSubscriptionStatus(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not authenticated'
                ], 401);
            }

            $activeSubscription = $user->activeSubscription();

            return response()->json([
                'success' => true,
                'has_active_subscription' => $user->hasActiveSubscription(),
                'subscription_status' => $user->getSubscriptionStatus(),
                'is_on_trial' => $user->isOnTrial(),
                'trial_days_remaining' => $user->getTrialDaysRemaining(),
                'next_payment_date' => $user->getNextPaymentDate(),
                'can_cancel' => $user->canCancelSubscription(),
                'subscription' => $activeSubscription ? [
                    'id' => $activeSubscription->id,
                    'plan_name' => $activeSubscription->subscriptionPlan->name,
                    'amount' => $activeSubscription->formatted_amount,
                    'status' => $activeSubscription->display_status,
                    'current_period_end' => $activeSubscription->current_period_end,
                    'trial_end_date' => $activeSubscription->trial_end_date,
                    'canceled_at' => $activeSubscription->canceled_at,
                ] : null
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to get subscription status',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cancel user's subscription
     *
     * POST /api/subscriptions/cancel
     * {
     *   "cancel_at_period_end": true // optional, defaults to true
     * }
     */
    public function cancelSubscription(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not authenticated'
                ], 401);
            }

            $data = $request->validate([
                'cancel_at_period_end' => 'sometimes|boolean'
            ]);

            $cancelAtPeriodEnd = $data['cancel_at_period_end'] ?? true;

            $result = $this->subscriptionService->cancelSubscription($user, $cancelAtPeriodEnd);

            if (!$result['success']) {
                return response()->json($result, 422);
            }

            return response()->json([
                'success' => true,
                'message' => $cancelAtPeriodEnd ?
                    'Subscription will be canceled at the end of the current period' :
                    'Subscription canceled immediately',
                'subscription' => [
                    'id' => $result['subscription']->id,
                    'status' => $result['subscription']->display_status,
                    'canceled_at' => $result['subscription']->canceled_at,
                    'ends_at' => $result['subscription']->ends_at,
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to cancel subscription',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Resume canceled subscription
     *
     * POST /api/subscriptions/resume
     */
    public function resumeSubscription(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not authenticated'
                ], 401);
            }

            $result = $this->subscriptionService->resumeSubscription($user);

            if (!$result['success']) {
                return response()->json($result, 422);
            }

            return response()->json([
                'success' => true,
                'message' => 'Subscription resumed successfully',
                'subscription' => [
                    'id' => $result['subscription']->id,
                    'status' => $result['subscription']->display_status,
                    'canceled_at' => $result['subscription']->canceled_at,
                    'ends_at' => $result['subscription']->ends_at,
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to resume subscription',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get user's subscription history
     *
     * GET /api/subscriptions/history
     */
    public function getSubscriptionHistory(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not authenticated'
                ], 401);
            }

            $subscriptions = $user->subscriptions()
                ->with('subscriptionPlan')
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function ($subscription) {
                    return [
                        'id' => $subscription->id,
                        'plan_name' => $subscription->subscriptionPlan->name,
                        'amount' => $subscription->formatted_amount,
                        'status' => $subscription->display_status,
                        'purchased_at' => $subscription->purchased_at,
                        'trial_start_date' => $subscription->trial_start_date,
                        'trial_end_date' => $subscription->trial_end_date,
                        'current_period_start' => $subscription->current_period_start,
                        'current_period_end' => $subscription->current_period_end,
                        'canceled_at' => $subscription->canceled_at,
                        'ends_at' => $subscription->ends_at,
                    ];
                });

            return response()->json([
                'success' => true,
                'subscriptions' => $subscriptions
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to get subscription history',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get user's payment history
     *
     * GET /api/subscriptions/payments
     */
    public function getPaymentHistory(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not authenticated'
                ], 401);
            }

            $payments = $user->paymentHistory()
                ->with(['userSubscription.subscriptionPlan'])
                ->orderBy('payment_date', 'desc')
                ->get()
                ->map(function ($payment) {
                    return [
                        'id' => $payment->id,
                        'type' => $payment->display_type,
                        'status' => $payment->display_status,
                        'amount' => $payment->formatted_amount,
                        'payment_date' => $payment->payment_date,
                        'description' => $payment->description,
                        'plan_name' => $payment->userSubscription?->subscriptionPlan?->name,
                        'coupon_code' => $payment->coupon_code,
                        'discount_amount' => $payment->discount_amount,
                        'failure_reason' => $payment->failure_reason,
                    ];
                });

            return response()->json([
                'success' => true,
                'payments' => $payments,
                'total_paid' => $user->getTotalAmountPaid()
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to get payment history',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Validate coupon code
     *
     * POST /api/subscriptions/validate-coupon
     * {
     *   "coupon_code": "SAVE20",
     *   "plan_id": 1
     * }
     */
    public function validateCoupon(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not authenticated'
                ], 401);
            }

            $data = $request->validate([
                'coupon_code' => 'required|string',
                'plan_id' => 'required|integer|exists:subscription_plans,id'
            ]);

            $plan = SubscriptionPlan::find($data['plan_id']);

            $result = $this->subscriptionService->validateCoupon(
                $data['coupon_code'],
                $user->id,
                $data['plan_id'],
                $plan->amount
            );

            if (!$result['success']) {
                return response()->json($result, 422);
            }

            return response()->json([
                'success' => true,
                'coupon' => [
                    'code' => $result['coupon']->code,
                    'name' => $result['coupon']->name,
                    'description' => $result['coupon']->description,
                    'type' => $result['coupon']->type,
                    'formatted_discount' => $result['coupon']->formatted_discount,
                    'discount_amount' => $result['discount_amount'],
                ],
                'message' => 'Coupon is valid'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to validate coupon',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get available subscription plans
     *
     * GET /api/subscriptions/plans
     */
    public function getAvailablePlans(Request $request): JsonResponse
    {
        try {
            $plans = SubscriptionPlan::active()
                ->subscriptions()
                ->orderBy('amount')
                ->get()
                ->map(function ($plan) {
                    return [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'amount' => $plan->amount,
                        'formatted_amount' => $plan->formatted_amount,
                        'currency' => $plan->currency,
                        'interval' => $plan->interval,
                        'trial_days' => $plan->trial_days,
                        'has_trial' => $plan->hasTrialPeriod(),
                    ];
                });

            return response()->json([
                'success' => true,
                'plans' => $plans
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to get available plans',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
