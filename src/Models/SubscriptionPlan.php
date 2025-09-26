<?php

namespace Rsp\StripeSubscriptionManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class SubscriptionPlan extends Model
{
    protected $fillable = [
        'name',
        'stripe_plan_id',
        'type',
        'amount',
        'currency',
        'interval',
        'trial_days',
        'is_active'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'trial_days' => 'integer',
        'is_active' => 'boolean',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeSubscriptions(Builder $query): Builder
    {
        return $query->where('type', 'subscription');
    }

    public function scopePayments(Builder $query): Builder
    {
        return $query->where('type', 'payment');
    }

    public function getAmountInCentsAttribute(): int
    {
        return (int) ($this->amount * 100);
    }

    public function getFormattedAmountAttribute(): string
    {
        return strtoupper($this->currency) . ' ' . number_format($this->amount, 2);
    }

    public function isSubscription(): bool
    {
        return $this->type === 'subscription';
    }

    public function isPayment(): bool
    {
        return $this->type === 'payment';
    }

    public function hasTrialPeriod(): bool
    {
        return $this->trial_days > 0;
    }

    public function getTrialEndDate(): ?\Carbon\Carbon
    {
        if (!$this->hasTrialPeriod()) {
            return null;
        }

        return now()->addDays($this->trial_days);
    }
}
