<?php

namespace Rsp\StripeSubscriptionManager\Services;

use Rsp\StripeSubscriptionManager\Models\SubscriptionPlan;
use Rsp\StripeSubscriptionManager\Models\UserSubscription;
use Rsp\StripeSubscriptionManager\Models\PaymentHistory;
use Rsp\StripeSubscriptionManager\Models\Coupon;
use Illuminate\Database\Eloquent\Model;
use Stripe\Stripe;
use Stripe\Checkout\Session;
use Stripe\Subscription;
use Stripe\Customer;
use Exception;

class SubscriptionService
{
    protected StripeService $stripeService;

    public function __construct(StripeService $stripeService)
    {
        $this->stripeService = $stripeService;
        Stripe::setApiKey(config('stripe-subscription-manager.stripe_secret'));
    }

    /**
     * Check if user can purchase subscription
     */
    public function canUserPurchaseSubscription(Model $user): array
    {
        if ($user->hasActiveSubscription()) {
            return [
                'success' => false,
                'error' => 'User already has an active subscription',
                'code' => 'ACTIVE_SUBSCRIPTION_EXISTS'
            ];
        }

        return ['success' => true];
    }

    /**
     * Create checkout session for subscription
     */
    public function createCheckoutSession(Model $user, int $planId, array $options = []): array
    {
        try {
            // Check if user can purchase subscription
            $canPurchase = $this->canUserPurchaseSubscription($user);
            if (!$canPurchase['success']) {
                return $canPurchase;
            }

            // Get subscription plan
            $plan = SubscriptionPlan::find($planId);
            if (!$plan || !$plan->is_active) {
                return [
                    'success' => false,
                    'error' => 'Invalid or inactive subscription plan'
                ];
            }

            // Get or create Stripe customer
            $stripeUser = $user->getOrCreateStripeCustomer();

            // Prepare session data
            $sessionData = [
                'customer' => $stripeUser->stripe_customer_id,
                'payment_method_types' => ['card'],
                'line_items' => [
                    [
                        'price' => $plan->stripe_plan_id,
                        'quantity' => 1,
                    ]
                ],
                'mode' => 'subscription',
                'success_url' => $options['success_url'] ?? $this->getSuccessUrl(),
                'cancel_url' => $options['cancel_url'] ?? $this->getCancelUrl(),
                'metadata' => [
                    'user_id' => $user->id,
                    'plan_id' => $planId,
                ],
            ];

            // Add trial period if plan has trial days
            if ($plan->hasTrialPeriod()) {
                $sessionData['subscription_data'] = [
                    'trial_period_days' => $plan->trial_days,
                ];
            }

            // Handle coupon if provided
            if (isset($options['coupon_code'])) {
                $couponValidation = $this->validateCoupon($options['coupon_code'], $user->id, $planId, $plan->amount);
                if ($couponValidation['success']) {
                    $sessionData['discounts'] = [
                        ['coupon' => $couponValidation['coupon']->stripe_coupon_id]
                    ];
                } else {
                    return $couponValidation;
                }
            }

            // Allow custom metadata
            if (isset($options['metadata'])) {
                $sessionData['metadata'] = array_merge($sessionData['metadata'], $options['metadata']);
            }

            // Create checkout session
            $session = Session::create($sessionData);

            return [
                'success' => true,
                'session_id' => $session->id,
                'session_url' => $session->url,
                'session' => $session
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Failed to create checkout session: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Validate coupon
     */
    public function validateCoupon(string $couponCode, int $userId, int $planId, float $orderAmount): array
    {
        $coupon = Coupon::where('code', $couponCode)->first();

        if (!$coupon) {
            return [
                'success' => false,
                'error' => 'Invalid coupon code'
            ];
        }

        if (!$coupon->canBeUsedBy($userId, $planId, $orderAmount)) {
            return [
                'success' => false,
                'error' => 'Coupon cannot be used for this purchase'
            ];
        }

        return [
            'success' => true,
            'coupon' => $coupon,
            'discount_amount' => $coupon->calculateDiscount($orderAmount)
        ];
    }

    /**
     * Handle successful subscription creation from webhook
     */
    public function handleSubscriptionCreated(array $subscriptionData): array
    {
        try {
            $stripeSubscription = $subscriptionData['data']['object'];

            // Get user from metadata
            $userId = $stripeSubscription['metadata']['user_id'] ?? null;
            $planId = $stripeSubscription['metadata']['plan_id'] ?? null;

            if (!$userId || !$planId) {
                return [
                    'success' => false,
                    'error' => 'Missing user_id or plan_id in subscription metadata'
                ];
            }

            // Get user and plan
            $userModel = config('auth.providers.users.model', 'App\Models\User');
            $user = $userModel::find($userId);
            $plan = SubscriptionPlan::find($planId);

            if (!$user || !$plan) {
                return [
                    'success' => false,
                    'error' => 'User or plan not found'
                ];
            }

            // Create user subscription record
            $subscription = UserSubscription::create([
                'user_id' => $userId,
                'subscription_plan_id' => $planId,
                'stripe_subscription_id' => $stripeSubscription['id'],
                'stripe_customer_id' => $stripeSubscription['customer'],
                'stripe_payment_method_id' => $stripeSubscription['default_payment_method'],
                'status' => $stripeSubscription['status'],
                'purchased_at' => now(),
                'trial_start_date' => $stripeSubscription['trial_start'] ?
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription['trial_start']) : null,
                'trial_end_date' => $stripeSubscription['trial_end'] ?
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription['trial_end']) : null,
                'current_period_start' => \Carbon\Carbon::createFromTimestamp($stripeSubscription['current_period_start']),
                'current_period_end' => \Carbon\Carbon::createFromTimestamp($stripeSubscription['current_period_end']),
                'next_payment_date' => $stripeSubscription['status'] === 'trialing' ?
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription['trial_end']) :
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription['current_period_end']),
                'amount' => $plan->amount,
                'currency' => $plan->currency,
                'interval' => $plan->interval,
                'metadata' => $stripeSubscription['metadata'] ?? null,
                'last_synced_at' => now(),
            ]);

            return [
                'success' => true,
                'subscription' => $subscription
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Failed to handle subscription creation: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Handle payment success from webhook
     */
    public function handlePaymentSuccess(array $paymentData): array
    {
        try {
            $paymentIntent = $paymentData['data']['object'];

            // Get subscription if this is a subscription payment
            $subscription = null;
            if (isset($paymentIntent['invoice'])) {
                $invoice = \Stripe\Invoice::retrieve($paymentIntent['invoice']);
                if ($invoice->subscription) {
                    $subscription = UserSubscription::where('stripe_subscription_id', $invoice->subscription)->first();
                }
            }

            // Create payment history record
            $paymentHistory = PaymentHistory::create([
                'user_id' => $subscription ? $subscription->user_id : null,
                'user_subscription_id' => $subscription ? $subscription->id : null,
                'subscription_plan_id' => $subscription ? $subscription->subscription_plan_id : null,
                'stripe_payment_intent_id' => $paymentIntent['id'],
                'stripe_customer_id' => $paymentIntent['customer'],
                'stripe_subscription_id' => $subscription ? $subscription->stripe_subscription_id : null,
                'stripe_invoice_id' => $paymentIntent['invoice'] ?? null,
                'type' => $subscription ? 'subscription' : 'one_time',
                'status' => 'succeeded',
                'amount' => $paymentIntent['amount'] / 100, // Convert from cents
                'currency' => $paymentIntent['currency'],
                'payment_method_type' => $paymentIntent['payment_method_types'][0] ?? null,
                'payment_method_id' => $paymentIntent['payment_method'] ?? null,
                'payment_date' => now(),
                'description' => $paymentIntent['description'] ?? null,
                'metadata' => $paymentIntent['metadata'] ?? null,
            ]);

            return [
                'success' => true,
                'payment_history' => $paymentHistory
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Failed to handle payment success: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Cancel subscription
     */
    public function cancelSubscription(Model $user, bool $cancelAtPeriodEnd = true): array
    {
        try {
            $activeSubscription = $user->activeSubscription();

            if (!$activeSubscription) {
                return [
                    'success' => false,
                    'error' => 'No active subscription found'
                ];
            }

            if (!$activeSubscription->canBeCanceled()) {
                return [
                    'success' => false,
                    'error' => 'Subscription cannot be canceled'
                ];
            }

            // Cancel subscription in Stripe
            $stripeSubscription = Subscription::retrieve($activeSubscription->stripe_subscription_id);

            if ($cancelAtPeriodEnd) {
                $stripeSubscription->cancel_at_period_end = true;
                $stripeSubscription->save();

                // Update local record
                $activeSubscription->update([
                    'canceled_at' => now(),
                    'ends_at' => $activeSubscription->current_period_end,
                    'last_synced_at' => now(),
                ]);
            } else {
                $stripeSubscription->cancel();

                // Update local record
                $activeSubscription->update([
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ends_at' => now(),
                    'last_synced_at' => now(),
                ]);
            }

            return [
                'success' => true,
                'subscription' => $activeSubscription->fresh(),
                'canceled_at_period_end' => $cancelAtPeriodEnd
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Failed to cancel subscription: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Resume canceled subscription
     */
    public function resumeSubscription(Model $user): array
    {
        try {
            $canceledSubscription = $user->subscriptions()
                ->where('status', 'canceled')
                ->where('ends_at', '>', now())
                ->first();

            if (!$canceledSubscription) {
                return [
                    'success' => false,
                    'error' => 'No resumable subscription found'
                ];
            }

            // Resume subscription in Stripe
            $stripeSubscription = Subscription::retrieve($canceledSubscription->stripe_subscription_id);
            $stripeSubscription->cancel_at_period_end = false;
            $stripeSubscription->save();

            // Update local record
            $canceledSubscription->update([
                'status' => 'active',
                'canceled_at' => null,
                'ends_at' => null,
                'last_synced_at' => now(),
            ]);

            return [
                'success' => true,
                'subscription' => $canceledSubscription->fresh()
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Failed to resume subscription: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Sync subscription with Stripe
     */
    public function syncSubscription(UserSubscription $subscription): array
    {
        try {
            $stripeSubscription = Subscription::retrieve($subscription->stripe_subscription_id);

            $subscription->update([
                'status' => $stripeSubscription->status,
                'current_period_start' => \Carbon\Carbon::createFromTimestamp($stripeSubscription->current_period_start),
                'current_period_end' => \Carbon\Carbon::createFromTimestamp($stripeSubscription->current_period_end),
                'trial_start_date' => $stripeSubscription->trial_start ?
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription->trial_start) : null,
                'trial_end_date' => $stripeSubscription->trial_end ?
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription->trial_end) : null,
                'canceled_at' => $stripeSubscription->canceled_at ?
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription->canceled_at) : null,
                'ends_at' => $stripeSubscription->cancel_at_period_end ?
                    \Carbon\Carbon::createFromTimestamp($stripeSubscription->current_period_end) : null,
                'last_synced_at' => now(),
            ]);

            return [
                'success' => true,
                'subscription' => $subscription->fresh()
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => 'Failed to sync subscription: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Get success URL with proper URL generation
     */
    protected function getSuccessUrl(): string
    {
        $configUrl = config('stripe-subscription-manager.success_url');

        // If it's a relative path, convert to full URL
        if (str_starts_with($configUrl, '/')) {
            return url($configUrl);
        }

        return $configUrl;
    }

    /**
     * Get cancel URL with proper URL generation
     */
    protected function getCancelUrl(): string
    {
        $configUrl = config('stripe-subscription-manager.cancel_url');

        // If it's a relative path, convert to full URL
        if (str_starts_with($configUrl, '/')) {
            return url($configUrl);
        }

        return $configUrl;
    }
}
