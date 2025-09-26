<?php

namespace Rsp\StripeSubscriptionManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;

class UserSubscription extends Model
{
    protected $fillable = [
        'user_id',
        'subscription_plan_id',
        'stripe_subscription_id',
        'stripe_customer_id',
        'stripe_payment_method_id',
        'status',
        'purchased_at',
        'trial_start_date',
        'trial_end_date',
        'current_period_start',
        'current_period_end',
        'next_payment_date',
        'canceled_at',
        'ends_at',
        'amount',
        'currency',
        'interval',
        'coupon_code',
        'discount_amount',
        'discount_type',
        'metadata',
        'last_synced_at'
    ];

    protected $casts = [
        'purchased_at' => 'datetime',
        'trial_start_date' => 'datetime',
        'trial_end_date' => 'datetime',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'next_payment_date' => 'datetime',
        'canceled_at' => 'datetime',
        'ends_at' => 'datetime',
        'amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'metadata' => 'array',
        'last_synced_at' => 'datetime',
    ];

    /**
     * Get the user that owns this subscription
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', 'App\Models\User'));
    }

    /**
     * Get the subscription plan
     */
    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    /**
     * Get payment history for this subscription
     */
    public function paymentHistory(): HasMany
    {
        return $this->hasMany(PaymentHistory::class);
    }

    /**
     * Scope for active subscriptions
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    /**
     * Scope for canceled subscriptions
     */
    public function scopeCanceled(Builder $query): Builder
    {
        return $query->where('status', 'canceled');
    }

    /**
     * Scope for trialing subscriptions
     */
    public function scopeTrialing(Builder $query): Builder
    {
        return $query->where('status', 'trialing');
    }

    /**
     * Scope for subscriptions ending soon
     */
    public function scopeEndingSoon(Builder $query, int $days = 7): Builder
    {
        return $query->where('ends_at', '<=', now()->addDays($days))
                    ->where('ends_at', '>', now());
    }

    /**
     * Check if subscription is active
     */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Check if subscription is canceled
     */
    public function isCanceled(): bool
    {
        return $this->status === 'canceled';
    }

    /**
     * Check if subscription is in trial period
     */
    public function isTrialing(): bool
    {
        return $this->status === 'trialing' || 
               ($this->trial_end_date && $this->trial_end_date->isFuture());
    }

    /**
     * Check if subscription has ended
     */
    public function hasEnded(): bool
    {
        return $this->ends_at && $this->ends_at->isPast();
    }

    /**
     * Get days remaining in trial
     */
    public function trialDaysRemaining(): int
    {
        if (!$this->trial_end_date || $this->trial_end_date->isPast()) {
            return 0;
        }

        return $this->trial_end_date->diffInDays(now());
    }

    /**
     * Get days until next payment
     */
    public function daysUntilNextPayment(): int
    {
        if (!$this->next_payment_date) {
            return 0;
        }

        return max(0, $this->next_payment_date->diffInDays(now()));
    }

    /**
     * Get formatted amount
     */
    public function getFormattedAmountAttribute(): string
    {
        return strtoupper($this->currency) . ' ' . number_format($this->amount, 2);
    }

    /**
     * Get amount in cents for Stripe
     */
    public function getAmountInCentsAttribute(): int
    {
        return (int) ($this->amount * 100);
    }

    /**
     * Check if subscription can be canceled
     */
    public function canBeCanceled(): bool
    {
        return in_array($this->status, ['active', 'trialing']) && !$this->canceled_at;
    }

    /**
     * Check if subscription can be resumed
     */
    public function canBeResumed(): bool
    {
        return $this->status === 'canceled' && 
               $this->ends_at && 
               $this->ends_at->isFuture();
    }

    /**
     * Get subscription status for display
     */
    public function getDisplayStatusAttribute(): string
    {
        return match($this->status) {
            'active' => 'Active',
            'canceled' => 'Canceled',
            'trialing' => 'Trial',
            'past_due' => 'Past Due',
            'unpaid' => 'Unpaid',
            'incomplete' => 'Incomplete',
            'incomplete_expired' => 'Expired',
            default => ucfirst($this->status)
        };
    }
}