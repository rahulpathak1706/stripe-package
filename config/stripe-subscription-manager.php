<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Stripe Keys
    |--------------------------------------------------------------------------
    |
    | The Stripe publishable and secret keys from your Stripe dashboard.
    |
    */
   'stripe_key' => env('STRIPE_KEY'),
   'stripe_secret' => env('STRIPE_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Default Currency
    |--------------------------------------------------------------------------
    |
    | The default currency for plans when not specified.
    |
    */
    'currency' => env('STRIPE_CURRENCY', 'usd'),

    /*
    |--------------------------------------------------------------------------
    | Stripe Webhook
    |--------------------------------------------------------------------------
    |
    | The webhook endpoint secret from your Stripe dashboard.
    |
    */
    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Checkout URLs
    |--------------------------------------------------------------------------
    |
    | Default success and cancel URLs for Stripe checkout sessions.
    | These will be resolved at runtime when creating checkout sessions.
    |
    */
    'success_url' => env('STRIPE_SUCCESS_URL', '/subscription/success'),
    'cancel_url' => env('STRIPE_CANCEL_URL', '/subscription/cancel'),

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    |
    | Default pagination settings for plan listing.
    |
    */
    'pagination' => [
        'per_page' => 15,
        'max_per_page' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Subscription Settings
    |--------------------------------------------------------------------------
    |
    | Default settings for subscription management.
    |
    */
    'subscription' => [
        'allow_multiple_subscriptions' => false,
        'cancel_at_period_end' => true,
        'prorate_upgrades' => true,
        'invoice_limit' => 3, // Number of failed payment attempts
    ],

    /*
    |--------------------------------------------------------------------------
    | Trial Settings
    |--------------------------------------------------------------------------
    |
    | Default trial period settings.
    |
    */
    'trial' => [
        'default_days' => 7,
        'max_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Coupon Settings
    |--------------------------------------------------------------------------
    |
    | Settings for coupon functionality.
    |
    */
    'coupons' => [
        'enabled' => true,
        'case_sensitive' => false,
        'max_redemptions_per_customer' => 1,
    ],
];
