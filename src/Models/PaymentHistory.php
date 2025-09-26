<?php

namespace Rsp\StripeSubscriptionManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;

class PaymentHistory extends Model
{
    protected $table = 'payment_history';

    protected $fillable = [
        'user_id',
        'user_subscription_id',
        'subscription_plan_id',
        'stripe_payment_intent_id',
        'stripe_customer_id',
        'stripe_subscription_id',
        'stripe_invoice_id',
        'stripe_charge_id',
        'type',
        'status',
        'amount',
        'amount_refunded',
        'currency',
        'fee_amount',
        'net_amount',
        'payment_method_type',
        'payment_method_id',
        'payment_method_details',
        'coupon_code',
        'discount_amount',
        'discount_type',
        'payment_date',
        'current_period_start',
        'current_period_end',
        'next_payment_date',
        'refunded_at',
        'description',
        'failure_reason',
        'metadata'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_refunded' => 'decimal:2',
        'fee_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'payment_method_details' => 'array',
        'payment_date' => 'datetime',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'next_payment_date' => 'datetime',
        'refunded_at' => 'datetime',
        'metadata' => 'array',
    ];

    /**
     * Get the user that owns this payment
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', 'App\Models\User'));
    }

    /**
     * Get the subscription this payment belongs to
     */
    public function userSubscription(): BelongsTo
    {
        return $this->belongsTo(UserSubscription::class);
    }

    /**
     * Get the subscription plan
     */
    public function subscriptionPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class);
    }

    /**
     * Scope for successful payments
     */
    public function scopeSuccessful(Builder $query): Builder
    {
        return $query->where('status', 'succeeded');
    }

    /**
     * Scope for failed payments
     */
    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('status', 'failed');
    }

    /**
     * Scope for refunded payments
     */
    public function scopeRefunded(Builder $query): Builder
    {
        return $query->whereIn('status', ['refunded', 'partially_refunded']);
    }

    /**
     * Scope for subscription payments
     */
    public function scopeSubscriptionPayments(Builder $query): Builder
    {
        return $query->where('type', 'subscription');
    }

    /**
     * Scope for one-time payments
     */
    public function scopeOneTimePayments(Builder $query): Builder
    {
        return $query->where('type', 'one_time');
    }

    /**
     * Check if payment was successful
     */
    public function isSuccessful(): bool
    {
        return $this->status === 'succeeded';
    }

    /**
     * Check if payment failed
     */
    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    /**
     * Check if payment was refunded
     */
    public function isRefunded(): bool
    {
        return in_array($this->status, ['refunded', 'partially_refunded']);
    }

    /**
     * Check if payment is fully refunded
     */
    public function isFullyRefunded(): bool
    {
        return $this->status === 'refunded';
    }

    /**
     * Check if payment is partially refunded
     */
    public function isPartiallyRefunded(): bool
    {
        return $this->status === 'partially_refunded';
    }

    /**
     * Get formatted amount
     */
    public function getFormattedAmountAttribute(): string
    {
        return strtoupper($this->currency) . ' ' . number_format($this->amount, 2);
    }

    /**
     * Get formatted refunded amount
     */
    public function getFormattedRefundedAmountAttribute(): string
    {
        return strtoupper($this->currency) . ' ' . number_format($this->amount_refunded, 2);
    }

    /**
     * Get amount in cents for Stripe
     */
    public function getAmountInCentsAttribute(): int
    {
        return (int) ($this->amount * 100);
    }

    /**
     * Get net amount after refunds
     */
    public function getNetAmountAfterRefundsAttribute(): float
    {
        return $this->amount - $this->amount_refunded;
    }

    /**
     * Get payment status for display
     */
    public function getDisplayStatusAttribute(): string
    {
        return match($this->status) {
            'succeeded' => 'Successful',
            'pending' => 'Pending',
            'failed' => 'Failed',
            'canceled' => 'Canceled',
            'refunded' => 'Refunded',
            'partially_refunded' => 'Partially Refunded',
            default => ucfirst($this->status)
        };
    }

    /**
     * Get payment type for display
     */
    public function getDisplayTypeAttribute(): string
    {
        return match($this->type) {
            'subscription' => 'Subscription',
            'one_time' => 'One-time Payment',
            'refund' => 'Refund',
            'partial_refund' => 'Partial Refund',
            default => ucfirst(str_replace('_', ' ', $this->type))
        };
    }
}
