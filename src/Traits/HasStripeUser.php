<?php

namespace Rsp\StripeSubscriptionManager\Traits;

use Rsp\StripeSubscriptionManager\Models\StripeUser;
use Rsp\StripeSubscriptionManager\Models\UserSubscription;
use Rsp\StripeSubscriptionManager\Models\PaymentHistory;
use Rsp\StripeSubscriptionManager\Services\StripeService;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

trait HasStripeUser
{
    /**
     * Get the Stripe user record
     */
    public function stripeUserRsp(): HasOne
    {
        return $this->hasOne(StripeUser::class, 'user_id');
    }

    /**
     * Get user subscriptions
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(UserSubscription::class, 'user_id');
    }

    /**
     * Get user payment history
     */
    public function paymentHistory(): HasMany
    {
        return $this->hasMany(PaymentHistory::class, 'user_id');
    }

    /**
     * Get or create Stripe customer
     */
    public function getOrCreateStripeCustomer(): StripeUser
    {
        // Return existing if found
        if ($this->stripeUserRsp) {
            return $this->stripeUserRsp;
        }

        // Create new Stripe customer
        return $this->createStripeCustomer();
    }

    /**
     * Create Stripe customer
     */
    public function createStripeCustomer(array $additionalData = []): StripeUser
    {
        $stripeService = app(StripeService::class);

        $customerData = array_merge([
            'email' => $this->email,
            'name' => $this->name ?? null,
            'phone' => $this->phone ?? null,
        ], $additionalData);

        // Create customer in Stripe
        $stripeCustomer = $stripeService->createCustomer($customerData);

        if (!$stripeCustomer['success']) {
            throw new \Exception('Failed to create Stripe customer: ' . $stripeCustomer['error']);
        }

        // Create local record
        return $this->stripeUserRsp()->create([
            'stripe_customer_id' => $stripeCustomer['customer_id'],
            'customer_email' => $customerData['email'],
            'customer_name' => $customerData['name'],
            'customer_phone' => $customerData['phone'],
            'is_active' => true,
            'last_synced_at' => now(),
        ]);
    }

    /**
     * Get Stripe customer ID
     */
    public function getStripeId(): ?string
    {
        return $this->stripeUserRsp?->stripe_customer_id;
    }

    /**
     * Check if user has Stripe customer
     */
    public function hasStripeCustomer(): bool
    {
        return $this->stripeUserRsp !== null;
    }

    /**
     * Sync with Stripe customer data
     */
    public function syncStripeCustomer(): ?StripeUser
    {
        if (!$this->hasStripeCustomer()) {
            return null;
        }

        $stripeService = app(StripeService::class);
        $stripeCustomer = $stripeService->getCustomer($this->getStripeId());

        if ($stripeCustomer) {
            $this->stripeUserRsp->update([
                'customer_email' => $stripeCustomer->email,
                'customer_name' => $stripeCustomer->name,
                'customer_phone' => $stripeCustomer->phone,
                'last_synced_at' => now(),
            ]);
        }

        return $this->stripeUserRsp->fresh();
    }

    /**
     * Magic getter for Stripe fields
     * Allows $user->stripe_customer_id instead of $user->stripeUserRsp->stripe_customer_id
     */
    public function __get($key)
    {
        // Check if it's a stripe field
        if (str_starts_with($key, 'stripe_') || in_array($key, [
            'customer_email',
            'customer_name',
            'customer_phone',
            'customer_address',
            'payment_methods',
            'default_payment_method'
        ])) {
            return $this->stripeUserRsp?->{$key};
        }

        // Fall back to parent behavior
        return parent::__get($key);
    }

    /**
     * Magic setter for Stripe fields
     * Allows $user->stripe_customer_id = 'cus_123'
     */
    public function __set($key, $value)
    {
        // Check if it's a stripe field
        if (str_starts_with($key, 'stripe_') || in_array($key, [
            'customer_email',
            'customer_name',
            'customer_phone',
            'customer_address',
            'payment_methods',
            'default_payment_method'
        ])) {
            if ($this->stripeUserRsp) {
                $this->stripeUserRsp->{$key} = $value;
                return;
            }
        }

        // Fall back to parent behavior
        parent::__set($key, $value);
    }

    /**
     * Check if attribute exists (for magic methods)
     */
    public function __isset($key)
    {
        // Check stripe fields
        if (str_starts_with($key, 'stripe_') || in_array($key, [
            'customer_email',
            'customer_name',
            'customer_phone',
            'customer_address',
            'payment_methods',
            'default_payment_method'
        ])) {
            return $this->stripeUserRsp && isset($this->stripeUserRsp->{$key});
        }

        return parent::__isset($key);
    }

    /**
     * Get active subscription
     */
    public function activeSubscription(): ?UserSubscription
    {
        return $this->subscriptions()->active()->first();
    }

    /**
     * Check if user has active subscription
     */
    public function hasActiveSubscription(): bool
    {
        return $this->subscriptions()->active()->exists();
    }

    /**
     * Check if user has any subscription (active or canceled)
     */
    public function hasAnySubscription(): bool
    {
        return $this->subscriptions()->exists();
    }

    /**
     * Get subscription by plan
     */
    public function getSubscriptionByPlan(int $planId): ?UserSubscription
    {
        return $this->subscriptions()
            ->where('subscription_plan_id', $planId)
            ->active()
            ->first();
    }

    /**
     * Check if user has subscription for specific plan
     */
    public function hasSubscriptionForPlan(int $planId): bool
    {
        return $this->subscriptions()
            ->where('subscription_plan_id', $planId)
            ->active()
            ->exists();
    }

    /**
     * Get user's trial subscriptions
     */
    public function trialSubscriptions()
    {
        return $this->subscriptions()->trialing();
    }

    /**
     * Check if user is on trial
     */
    public function isOnTrial(): bool
    {
        return $this->subscriptions()->trialing()->exists();
    }

    /**
     * Get canceled subscriptions
     */
    public function canceledSubscriptions()
    {
        return $this->subscriptions()->canceled();
    }

    /**
     * Get successful payments
     */
    public function successfulPayments()
    {
        return $this->paymentHistory()->successful();
    }

    /**
     * Get failed payments
     */
    public function failedPayments()
    {
        return $this->paymentHistory()->failed();
    }

    /**
     * Get total amount paid
     */
    public function getTotalAmountPaid(): float
    {
        return $this->paymentHistory()
            ->successful()
            ->sum('amount');
    }

    /**
     * Get last payment
     */
    public function getLastPayment(): ?PaymentHistory
    {
        return $this->paymentHistory()
            ->successful()
            ->latest('payment_date')
            ->first();
    }

    /**
     * Check if user can purchase subscription
     */
    public function canPurchaseSubscription(): bool
    {
        // User cannot purchase if they already have an active subscription
        return !$this->hasActiveSubscription();
    }

    /**
     * Get subscription status for display
     */
    public function getSubscriptionStatus(): string
    {
        $activeSubscription = $this->activeSubscription();

        if (!$activeSubscription) {
            return 'No Active Subscription';
        }

        return $activeSubscription->display_status;
    }

    /**
     * Get next payment date
     */
    public function getNextPaymentDate(): ?\Carbon\Carbon
    {
        $activeSubscription = $this->activeSubscription();

        return $activeSubscription?->next_payment_date;
    }

    /**
     * Check if subscription can be canceled
     */
    public function canCancelSubscription(): bool
    {
        $activeSubscription = $this->activeSubscription();

        return $activeSubscription && $activeSubscription->canBeCanceled();
    }

    /**
     * Get days remaining in trial
     */
    public function getTrialDaysRemaining(): int
    {
        $trialSubscription = $this->subscriptions()->trialing()->first();

        return $trialSubscription ? $trialSubscription->trialDaysRemaining() : 0;
    }

    /**
     * Check if user is a first-time customer
     */
    public function isFirstTimeCustomer(): bool
    {
        return !$this->paymentHistory()->successful()->exists();
    }

    /**
     * Subscribe user to a plan
     *
     * @param int $planId The subscription plan ID
     * @param array $options Additional options (coupon_code, success_url, cancel_url, metadata)
     * @return array Result array with success status and data
     * @throws \Exception If user has active subscription
     */
    public function subscribe(int $planId, array $options = []): array
    {
        // Check if user has active subscription
        if ($this->hasActiveSubscription()) {
            throw new \Exception('User has active subscription');
        }

        // Get subscription service
        $subscriptionService = app(\Rsp\StripeSubscriptionManager\Services\SubscriptionService::class);

        // Create checkout session
        return $subscriptionService->createCheckoutSession($this, $planId, $options);
    }

    /**
     * Cancel user's active subscription
     *
     * @param bool $cancelAtPeriodEnd Whether to cancel at the end of the current billing period
     * @param array $options Additional options (reason, metadata)
     * @return array Result array with success status and data
     * @throws \Exception If no active subscription found
     */
    public function cancelSubscription(bool $cancelAtPeriodEnd = true, array $options = []): array
    {
        // Check if user has active subscription
        if (!$this->hasActiveSubscription()) {
            throw new \Exception('No active subscription found to cancel');
        }

        // Get subscription service
        $subscriptionService = app(\Rsp\StripeSubscriptionManager\Services\SubscriptionService::class);

        // Cancel the subscription
        return $subscriptionService->cancelSubscription($this, $cancelAtPeriodEnd, $options);
    }
}
