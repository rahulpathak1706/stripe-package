<?php

namespace Rsp\StripeSubscriptionManager\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StripeUser extends Model
{
    protected $fillable = [
        'user_id',
        'stripe_customer_id',
        'stripe_payment_method_id',
        'default_payment_method',
        'payment_methods',
        'customer_email',
        'customer_name',
        'customer_phone',
        'customer_address',
        'is_active',
        'last_synced_at'
    ];

    protected $casts = [
        'payment_methods' => 'array',
        'customer_address' => 'array',
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
    ];

    /**
     * Get the user that owns this Stripe record
     * Note: This assumes your User model is App\Models\User
     * Developers can change this if using different namespace
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model', 'App\Models\User'));
    }

    /**
     * Scope for active stripe users
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Get Stripe customer ID
     */
    public function getStripeId(): string
    {
        return $this->stripe_customer_id;
    }

    /**
     * Check if user has default payment method
     */
    public function hasDefaultPaymentMethod(): bool
    {
        return !is_null($this->default_payment_method);
    }

    /**
     * Get payment methods as array
     */
    public function getPaymentMethods(): array
    {
        return $this->payment_methods ?? [];
    }
}
