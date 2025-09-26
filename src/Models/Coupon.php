<?php

namespace Rsp\StripeSubscriptionManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;

class Coupon extends Model
{
    protected $fillable = [
        'code',
        'stripe_coupon_id',
        'name',
        'description',
        'type',
        'value',
        'currency',
        'max_redemptions',
        'times_redeemed',
        'max_redemptions_per_customer',
        'valid_from',
        'valid_until',
        'minimum_amount',
        'applicable_plans',
        'first_time_customers_only',
        'is_active',
        'metadata'
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'minimum_amount' => 'decimal:2',
        'max_redemptions' => 'integer',
        'times_redeemed' => 'integer',
        'max_redemptions_per_customer' => 'integer',
        'valid_from' => 'datetime',
        'valid_until' => 'datetime',
        'applicable_plans' => 'array',
        'first_time_customers_only' => 'boolean',
        'is_active' => 'boolean',
        'metadata' => 'array',
    ];

    /**
     * Scope for active coupons
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope for valid coupons (within date range)
     */
    public function scopeValid(Builder $query): Builder
    {
        $now = now();
        return $query->where(function ($q) use ($now) {
            $q->where(function ($subQ) use ($now) {
                $subQ->whereNull('valid_from')
                     ->orWhere('valid_from', '<=', $now);
            })->where(function ($subQ) use ($now) {
                $subQ->whereNull('valid_until')
                     ->orWhere('valid_until', '>=', $now);
            });
        });
    }

    /**
     * Scope for percentage coupons
     */
    public function scopePercentage(Builder $query): Builder
    {
        return $query->where('type', 'percent');
    }

    /**
     * Scope for fixed amount coupons
     */
    public function scopeFixed(Builder $query): Builder
    {
        return $query->where('type', 'fixed');
    }

    /**
     * Scope for coupons that haven't reached max redemptions
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->whereNull('max_redemptions')
              ->orWhereRaw('times_redeemed < max_redemptions');
        });
    }

    /**
     * Check if coupon is currently valid
     */
    public function isValid(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        $now = now();

        // Check valid_from date
        if ($this->valid_from && $this->valid_from->isFuture()) {
            return false;
        }

        // Check valid_until date
        if ($this->valid_until && $this->valid_until->isPast()) {
            return false;
        }

        return true;
    }

    /**
     * Check if coupon has reached maximum redemptions
     */
    public function hasReachedMaxRedemptions(): bool
    {
        if (!$this->max_redemptions) {
            return false;
        }

        return $this->times_redeemed >= $this->max_redemptions;
    }

    /**
     * Check if coupon can be used by a specific user
     */
    public function canBeUsedBy($userId, $planId = null, $orderAmount = null): bool
    {
        // Check if coupon is valid
        if (!$this->isValid()) {
            return false;
        }

        // Check if max redemptions reached
        if ($this->hasReachedMaxRedemptions()) {
            return false;
        }

        // Check minimum amount requirement
        if ($this->minimum_amount && $orderAmount && $orderAmount < $this->minimum_amount) {
            return false;
        }

        // Check if coupon applies to specific plans
        if ($this->applicable_plans && $planId && !in_array($planId, $this->applicable_plans)) {
            return false;
        }

        // Check per-customer redemption limit
        if ($this->max_redemptions_per_customer) {
            $userRedemptions = PaymentHistory::where('user_id', $userId)
                ->where('coupon_code', $this->code)
                ->count();

            if ($userRedemptions >= $this->max_redemptions_per_customer) {
                return false;
            }
        }

        // Check if it's for first-time customers only
        if ($this->first_time_customers_only) {
            $hasExistingSubscriptions = UserSubscription::where('user_id', $userId)
                ->where('status', '!=', 'canceled')
                ->exists();

            if ($hasExistingSubscriptions) {
                return false;
            }
        }

        return true;
    }

    /**
     * Calculate discount amount for given order amount
     */
    public function calculateDiscount(float $orderAmount): float
    {
        if ($this->type === 'percent') {
            return ($orderAmount * $this->value) / 100;
        }

        // Fixed amount discount
        return min($this->value, $orderAmount);
    }

    /**
     * Get formatted discount value
     */
    public function getFormattedDiscountAttribute(): string
    {
        if ($this->type === 'percent') {
            return $this->value . '%';
        }

        return strtoupper($this->currency) . ' ' . number_format($this->value, 2);
    }

    /**
     * Increment redemption count
     */
    public function incrementRedemptions(): void
    {
        $this->increment('times_redeemed');
    }

    /**
     * Check if coupon is expired
     */
    public function isExpired(): bool
    {
        return $this->valid_until && $this->valid_until->isPast();
    }

    /**
     * Check if coupon is not yet active
     */
    public function isNotYetActive(): bool
    {
        return $this->valid_from && $this->valid_from->isFuture();
    }

    /**
     * Get days until expiration
     */
    public function daysUntilExpiration(): ?int
    {
        if (!$this->valid_until) {
            return null;
        }

        if ($this->valid_until->isPast()) {
            return 0;
        }

        return $this->valid_until->diffInDays(now());
    }

    /**
     * Get coupon status for display
     */
    public function getDisplayStatusAttribute(): string
    {
        if (!$this->is_active) {
            return 'Inactive';
        }

        if ($this->isExpired()) {
            return 'Expired';
        }

        if ($this->isNotYetActive()) {
            return 'Not Yet Active';
        }

        if ($this->hasReachedMaxRedemptions()) {
            return 'Max Redemptions Reached';
        }

        return 'Active';
    }

    /**
     * Get usage statistics
     */
    public function getUsageStatsAttribute(): array
    {
        return [
            'times_used' => $this->times_redeemed,
            'max_uses' => $this->max_redemptions,
            'remaining_uses' => $this->max_redemptions ? ($this->max_redemptions - $this->times_redeemed) : null,
            'usage_percentage' => $this->max_redemptions ?
                round(($this->times_redeemed / $this->max_redemptions) * 100, 2) : null
        ];
    }
}
