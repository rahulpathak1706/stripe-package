<?php

namespace Rsp\StripeSubscriptionManager\Services;

use Stripe\Stripe;
use Stripe\Product;
use Stripe\Price;
use Stripe\Customer;
use Exception;

class StripeService
{
    public function __construct()
    {
        Stripe::setApiKey(config('cashier.secret'));
    }

    /**
     * Create a product and price in Stripe
     */
    public function createPlan($name, $amount, $currency, $type, $interval = null)
    {
        try {
            // Create product
            $product = Product::create([
                'name' => $name,
                'type' => 'service',
            ]);

            // Create price
            $priceData = [
                'unit_amount' => $amount * 100, // Convert to cents
                'currency' => $currency,
                'product' => $product->id,
            ];

            // Add recurring data for subscriptions
            if ($type === 'subscription' && $interval) {
                $priceData['recurring'] = [
                    'interval' => $interval,
                ];
            }

            $price = Price::create($priceData);

            return [
                'success' => true,
                'stripe_plan_id' => $price->id,
                'product_id' => $product->id,
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Get plan from Stripe
     */
    public function getPlan($stripePlanId)
    {
        try {
            return Price::retrieve($stripePlanId);
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Create customer in Stripe
     */
    public function createCustomer(array $customerData)
    {
        try {
            $customer = Customer::create($customerData);

            return [
                'success' => true,
                'customer_id' => $customer->id,
                'customer' => $customer,
            ];

        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Get customer from Stripe
     */
    public function getCustomer($stripeCustomerId)
    {
        try {
            return Customer::retrieve($stripeCustomerId);
        } catch (Exception $e) {
            return null;
        }
    }
}
