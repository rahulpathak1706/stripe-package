<?php

namespace Rsp\StripeSubscriptionManager\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Rsp\StripeSubscriptionManager\Services\SubscriptionService;
use Rsp\StripeSubscriptionManager\Models\UserSubscription;
use Rsp\StripeSubscriptionManager\Models\PaymentHistory;
use Rsp\StripeSubscriptionManager\Models\StripeUser;
use Rsp\StripeSubscriptionManager\Models\SubscriptionPlan;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;
use Exception;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class WebhookController extends Controller
{
    protected SubscriptionService $subscriptionService;

    public function __construct(SubscriptionService $subscriptionService)
    {
        $this->subscriptionService = $subscriptionService;
    }

    /**
     * Handle Stripe webhook events
     */
    public function handleWebhook(Request $request): Response
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $endpointSecret = config('stripe-subscription-manager.webhook_secret');

        // Log incoming webhook for debugging
        Log::info('Received webhook', [
            'content_length' => strlen($payload),
            'has_signature' => !empty($sigHeader)
        ]);

        try {
            if (empty($endpointSecret)) {
                Log::warning('Webhook secret not configured');
                $event = json_decode($payload, false);
                $event = (object) [
                    'id' => $event->id,
                    'type' => $event->type,
                    'data' => $event->data
                ];
            } else {
                $event = Webhook::constructEvent($payload, $sigHeader, $endpointSecret);
            }

            // Log the parsed event
            Log::info('Webhook event parsed', [
                'event_id' => $event->id,
                'event_type' => $event->type,
                'has_data' => !empty($event->data),
                'object_type' => $event->data->object ?? 'unknown'
            ]);
        } catch (SignatureVerificationException $e) {
            Log::error('Webhook signature failed', ['error' => $e->getMessage()]);
            return response('Invalid signature', 400);
        } catch (Exception $e) {
            Log::error('Webhook parsing failed', ['error' => $e->getMessage()]);
            return response('Webhook error', 400);
        }

        try {
            $this->processWebhookEvent($event);
            return response('Webhook handled', 200);
        } catch (Exception $e) {
            Log::error('Webhook processing failed', [
                'event_type' => $event->type,
                'event_id' => $event->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return response('Webhook processing failed', 500);
        }
    }

    /**
     * Process webhook event based on type
     */
    protected function processWebhookEvent($event): void
    {
        switch ($event->type) {
            case 'customer.subscription.created':
                $this->handleSubscriptionCreated($event);
                break;
            case 'customer.subscription.updated':
                $this->handleSubscriptionUpdated($event);
                break;
            case 'customer.subscription.deleted':
                $this->handleSubscriptionDeleted($event);
                break;
            case 'invoice.payment_succeeded':
                $this->handleInvoicePaymentSucceeded($event);
                break;
            case 'invoice.payment_failed':
                $this->handleInvoicePaymentFailed($event);
                break;
            case 'payment_intent.succeeded':
                $this->handlePaymentIntentSucceeded($event);
                break;
            case 'payment_intent.payment_failed':
                $this->handlePaymentIntentFailed($event);
                break;
            case 'customer.created':
                $this->handleCustomerCreated($event);
                break;
            case 'customer.updated':
                $this->handleCustomerUpdated($event);
                break;
            case 'payment_method.attached':
                $this->handlePaymentMethodAttached($event);
                break;
            case 'setup_intent.succeeded':
                $this->handleSetupIntentSucceeded($event);
                break;
            case 'checkout.session.completed':
                $this->handleCheckoutSessionCompleted($event);
                break;
            case 'charge.succeeded':
                $this->handleChargeSucceeded($event);
                break;
            default:
                // Only log unhandled events in debug mode
                if (config('app.debug')) {
                    Log::info('Unhandled webhook event', ['event_type' => $event->type]);
                }
                break;
        }
    }

    /**
     * Find or create StripeUser record
     */
    protected function findOrCreateStripeUser($customerId, $customerData = null): ?StripeUser
    {
        // First try to find existing StripeUser
        $stripeUser = StripeUser::where('stripe_customer_id', $customerId)->first();

        if ($stripeUser) {
            return $stripeUser;
        }

        Log::info('StripeUser not found, attempting to create', [
            'customer_id' => $customerId,
            'has_customer_data' => !empty($customerData)
        ]);

        // If we have customer data with email, try to match with existing user
        if ($customerData && !empty($customerData->email)) {
            $userModel = config('auth.providers.users.model', 'App\Models\User');
            $user = $userModel::where('email', $customerData->email)->first();

            if ($user) {
                try {
                    $stripeUser = StripeUser::create([
                        'user_id' => $user->id,
                        'stripe_customer_id' => $customerId,
                        'customer_email' => $customerData->email,
                        'customer_name' => $customerData->name ?? null,
                        'customer_phone' => $customerData->phone ?? null,
                        'is_active' => true,
                        'last_synced_at' => now(),
                    ]);

                    Log::info('Successfully created StripeUser from customer email match', [
                        'stripe_user_id' => $stripeUser->id,
                        'user_id' => $user->id,
                        'customer_id' => $customerId,
                        'email' => $customerData->email
                    ]);

                    return $stripeUser;
                } catch (Exception $e) {
                    Log::error('Failed to create StripeUser', [
                        'customer_id' => $customerId,
                        'user_id' => $user->id,
                        'error' => $e->getMessage()
                    ]);
                }
            } else {
                Log::warning('No user found with matching email', [
                    'customer_id' => $customerId,
                    'email' => $customerData->email
                ]);
            }
        }

        return null;
    }

    /**
     * Detect subscription plan from Stripe subscription
     */
    protected function detectSubscriptionPlan($stripeSubscription): ?int
    {
        if (empty($stripeSubscription->items) || empty($stripeSubscription->items->data)) {
            return null;
        }

        $priceId = $stripeSubscription->items->data[0]->price->id ?? null;
        if (!$priceId) {
            return null;
        }

        $plan = SubscriptionPlan::where('stripe_plan_id', $priceId)
            ->orWhere('name', 'LIKE', '%' . $priceId . '%')
            ->first();

        Log::info('Subscription plan detection', [
            'price_id' => $priceId,
            'found_plan_id' => $plan ? $plan->id : null
        ]);

        return $plan ? $plan->id : null;
    }

    /**
     * Safe Carbon timestamp creation
     */
    protected function safeCreateFromTimestamp($timestamp): ?Carbon
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }

        try {
            return Carbon::createFromTimestamp($timestamp);
        } catch (Exception $e) {
            Log::warning('Invalid timestamp provided', [
                'timestamp' => $timestamp,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    /**
     * Handle subscription created event
     */
    protected function handleSubscriptionCreated($event): void
    {
        $stripeSubscription = $event->data->object;

        Log::info('Processing subscription created', [
            'event_id' => $event->id,
            'customer_id' => $stripeSubscription->customer,
            'subscription_id' => $stripeSubscription->id,
            'status' => $stripeSubscription->status
        ]);

        DB::transaction(function () use ($event, $stripeSubscription) {
            try {
                // Try service method first if metadata is available
                if (!empty($stripeSubscription->metadata)) {
                    $subscriptionData = [
                        'data' => [
                            'object' => $event->data->object->toArray()
                        ]
                    ];

                    $result = $this->subscriptionService->handleSubscriptionCreated($subscriptionData);

                    if ($result['success']) {
                        Log::info('Subscription created via service', [
                            'event_id' => $event->id,
                            'subscription_id' => $result['subscription']->id ?? 'unknown'
                        ]);
                        return;
                    }

                    Log::warning('Service method failed, using fallback', [
                        'event_id' => $event->id,
                        'error' => $result['error'] ?? 'Unknown error'
                    ]);
                }
            } catch (Exception $e) {
                Log::warning('Service method exception, using fallback', [
                    'event_id' => $event->id,
                    'error' => $e->getMessage()
                ]);
            }

            // Fallback method
            $this->createSubscriptionDirect($event, $stripeSubscription);
        });
    }

    /**
     * Create subscription record directly
     */
    protected function createSubscriptionDirect($event, $stripeSubscription): void
    {
        // Find or create StripeUser
        $stripeUser = $this->findOrCreateStripeUser($stripeSubscription->customer);

        if (!$stripeUser) {
            Log::error('Cannot create subscription - no user found and cannot create StripeUser', [
                'event_id' => $event->id,
                'customer_id' => $stripeSubscription->customer,
                'subscription_id' => $stripeSubscription->id,
                'help' => 'Manual intervention needed: Create StripeUser record or User account for this customer'
            ]);
            return;
        }

        // Check if subscription already exists
        $existingSubscription = UserSubscription::where('stripe_subscription_id', $stripeSubscription->id)->first();
        if ($existingSubscription) {
            Log::info('Subscription already exists, updating instead of creating', [
                'event_id' => $event->id,
                'existing_subscription_id' => $existingSubscription->id
            ]);

            // Update existing subscription
            $this->updateSubscriptionFromStripeData($existingSubscription, $stripeSubscription);
            return;
        }

        // Detect subscription plan
        $subscriptionPlanId = $this->detectSubscriptionPlan($stripeSubscription);

        // Validate required fields
        if (!$stripeSubscription->id || !$stripeSubscription->customer) {
            throw new Exception('Missing required subscription data');
        }

        try {
            $subscriptionData = [
                'user_id' => $stripeUser->user_id,
                'subscription_plan_id' => $subscriptionPlanId,
                'stripe_subscription_id' => $stripeSubscription->id,
                'stripe_customer_id' => $stripeSubscription->customer,
                'status' => $stripeSubscription->status,
                'purchased_at' => now(),
                'current_period_start' => $this->safeCreateFromTimestamp($stripeSubscription->current_period_start) ?? now(),
                'current_period_end' => $this->safeCreateFromTimestamp($stripeSubscription->current_period_end) ?? now()->addMonth(),
                'trial_start_date' => $this->safeCreateFromTimestamp($stripeSubscription->trial_start),
                'trial_end_date' => $this->safeCreateFromTimestamp($stripeSubscription->trial_end),
                'canceled_at' => $this->safeCreateFromTimestamp($stripeSubscription->canceled_at),
                'currency' => $stripeSubscription->currency ?? 'usd',
                'last_synced_at' => now(),
            ];

            // Set ends_at only if cancel_at_period_end is true
            if ($stripeSubscription->cancel_at_period_end && $stripeSubscription->current_period_end) {
                $subscriptionData['ends_at'] = $this->safeCreateFromTimestamp($stripeSubscription->current_period_end);
            }

            // Set next_payment_date
            if ($stripeSubscription->status === 'trialing' && $stripeSubscription->trial_end) {
                $subscriptionData['next_payment_date'] = $this->safeCreateFromTimestamp($stripeSubscription->trial_end);
            } elseif ($stripeSubscription->current_period_end) {
                $subscriptionData['next_payment_date'] = $this->safeCreateFromTimestamp($stripeSubscription->current_period_end);
            } else {
                $subscriptionData['next_payment_date'] = $subscriptionData['current_period_end'];
            }

            // Set interval if available
            if (!empty($stripeSubscription->items->data[0]->price->recurring->interval)) {
                $subscriptionData['interval'] = $stripeSubscription->items->data[0]->price->recurring->interval;
            }

            // Set amount if available
            if (!empty($stripeSubscription->items->data[0]->price->unit_amount)) {
                $subscriptionData['amount'] = $stripeSubscription->items->data[0]->price->unit_amount / 100;
            }

            // Set metadata if available
            if (!empty($stripeSubscription->metadata)) {
                $subscriptionData['metadata'] = $stripeSubscription->metadata;
            }

            $subscriptionRecord = UserSubscription::create($subscriptionData);

            Log::info('Successfully created subscription record', [
                'event_id' => $event->id,
                'subscription_record_id' => $subscriptionRecord->id,
                'user_id' => $stripeUser->user_id,
                'stripe_subscription_id' => $stripeSubscription->id,
                'status' => $stripeSubscription->status
            ]);
        } catch (Exception $e) {
            Log::error('Failed to create subscription record', [
                'event_id' => $event->id,
                'user_id' => $stripeUser->user_id,
                'error' => $e->getMessage(),
                'sql_error' => $e instanceof \Illuminate\Database\QueryException ? $e->errorInfo : null
            ]);
            throw $e;
        }
    }

    /**
     * Update subscription with Stripe data
     */
    protected function updateSubscriptionFromStripeData($subscription, $stripeSubscription): void
    {
        try {
            $updateData = [
                'status' => $stripeSubscription->status,
                'current_period_start' => $this->safeCreateFromTimestamp($stripeSubscription->current_period_start) ?? $subscription->current_period_start ?? now(),
                'current_period_end' => $this->safeCreateFromTimestamp($stripeSubscription->current_period_end) ?? $subscription->current_period_end ?? now()->addMonth(),
                'trial_start_date' => $this->safeCreateFromTimestamp($stripeSubscription->trial_start),
                'trial_end_date' => $this->safeCreateFromTimestamp($stripeSubscription->trial_end),
                'canceled_at' => $this->safeCreateFromTimestamp($stripeSubscription->canceled_at),
                'last_synced_at' => now(),
            ];

            // Set ends_at only if cancel_at_period_end is true
            if ($stripeSubscription->cancel_at_period_end && $stripeSubscription->current_period_end) {
                $updateData['ends_at'] = $this->safeCreateFromTimestamp($stripeSubscription->current_period_end);
            } else {
                $updateData['ends_at'] = null;
            }

            // Set next_payment_date
            if ($stripeSubscription->status === 'trialing' && $stripeSubscription->trial_end) {
                $updateData['next_payment_date'] = $this->safeCreateFromTimestamp($stripeSubscription->trial_end);
            } elseif ($stripeSubscription->current_period_end) {
                $updateData['next_payment_date'] = $this->safeCreateFromTimestamp($stripeSubscription->current_period_end);
            } else {
                $updateData['next_payment_date'] = $updateData['current_period_end'];
            }

            $subscription->update($updateData);

            Log::info('Successfully updated subscription', [
                'subscription_id' => $subscription->id,
                'new_status' => $stripeSubscription->status
            ]);
        } catch (Exception $e) {
            Log::error('Failed to update subscription', [
                'subscription_id' => $subscription->id,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Handle subscription updated event
     */
    protected function handleSubscriptionUpdated($event): void
    {
        $stripeSubscription = $event->data->object;

        DB::transaction(function () use ($event, $stripeSubscription) {
            $subscription = UserSubscription::where('stripe_subscription_id', $stripeSubscription->id)->first();

            if (!$subscription) {
                Log::warning('Subscription not found for update, attempting to create', [
                    'event_id' => $event->id,
                    'stripe_subscription_id' => $stripeSubscription->id
                ]);

                // Try to create the subscription if it doesn't exist
                $this->createSubscriptionDirect($event, $stripeSubscription);
                return;
            }

            $this->updateSubscriptionFromStripeData($subscription, $stripeSubscription);
        });
    }

    /**
     * Handle subscription deleted event
     */
    protected function handleSubscriptionDeleted($event): void
    {
        $stripeSubscription = $event->data->object;

        DB::transaction(function () use ($event, $stripeSubscription) {
            $subscription = UserSubscription::where('stripe_subscription_id', $stripeSubscription->id)->first();

            if (!$subscription) {
                Log::error('Subscription not found for deletion', [
                    'event_id' => $event->id,
                    'stripe_subscription_id' => $stripeSubscription->id
                ]);
                return;
            }

            try {
                $subscription->update([
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ends_at' => now(),
                    'last_synced_at' => now(),
                ]);

                Log::info('Successfully deleted subscription', [
                    'event_id' => $event->id,
                    'subscription_id' => $subscription->id
                ]);
            } catch (Exception $e) {
                Log::error('Failed to delete subscription', [
                    'event_id' => $event->id,
                    'subscription_id' => $subscription->id,
                    'error' => $e->getMessage()
                ]);
                throw $e;
            }
        });
    }

    /**
     * Create payment history record with proper validation
     */
    protected function createPaymentHistory(array $paymentData): ?PaymentHistory
    {
        // Validate required fields
        $required = ['user_id', 'amount', 'currency', 'status'];
        foreach ($required as $field) {
            if (!isset($paymentData[$field]) || $paymentData[$field] === null) {
                Log::error("Missing required payment field: {$field}", $paymentData);
                return null;
            }
        }

        // Validate user exists
        $userModel = config('auth.providers.users.model', 'App\Models\User');
        if (!$userModel::find($paymentData['user_id'])) {
            Log::error('User not found for payment history', ['user_id' => $paymentData['user_id']]);
            return null;
        }

        // Set default values for fields that might be required by database
        $defaults = [
            'stripe_payment_intent_id' => '', // Empty string instead of null if database doesn't allow null
            'stripe_invoice_id' => null,
            'stripe_subscription_id' => null,
            'stripe_charge_id' => null,
            'user_subscription_id' => null,
            'subscription_plan_id' => null,
            'amount_refunded' => 0,
            'fee_amount' => null,
            'net_amount' => null,
            'payment_method_type' => null,
            'payment_method_id' => null,
            'payment_method_details' => null,
            'coupon_code' => null,
            'discount_amount' => null,
            'discount_type' => null,
            'refunded_at' => null,
            'failure_reason' => null,
            'description' => 'Payment',
            'metadata' => null,
        ];

        // Merge defaults with provided data
        $paymentData = array_merge($defaults, $paymentData);

        // Handle period-related fields based on payment type
        $isOneTime = ($paymentData['type'] ?? 'one_time') === 'one_time';

        if ($isOneTime) {
            // For one-time payments, try to get period dates from subscription if user_subscription_id exists
            if (!empty($paymentData['user_subscription_id'])) {
                $subscription = UserSubscription::find($paymentData['user_subscription_id']);
                if ($subscription) {
                    $paymentData['current_period_start'] = $paymentData['current_period_start'] ?? $subscription->current_period_start;
                    $paymentData['current_period_end'] = $paymentData['current_period_end'] ?? $subscription->current_period_end;
                    $paymentData['next_payment_date'] = $paymentData['next_payment_date'] ?? $subscription->next_payment_date;
                }
            }

            // If still null, use payment date as fallback (only if database requires NOT NULL)
            $paymentData['current_period_start'] = $paymentData['current_period_start'] ?? $paymentData['payment_date'] ?? now();
            $paymentData['current_period_end'] = $paymentData['current_period_end'] ?? $paymentData['payment_date'] ?? now();
            $paymentData['next_payment_date'] = $paymentData['next_payment_date'] ?? null; // One-time payments don't have next payment
        } else {
            // For subscriptions, these should already be set, but provide fallbacks if needed
            $paymentData['current_period_start'] = $paymentData['current_period_start'] ?? now();
            $paymentData['current_period_end'] = $paymentData['current_period_end'] ?? now()->addMonth();
            $paymentData['next_payment_date'] = $paymentData['next_payment_date'] ?? $paymentData['current_period_end'];
        }

        // Convert metadata to array if it's a Stripe object
        if (isset($paymentData['metadata']) && is_object($paymentData['metadata'])) {
            $paymentData['metadata'] = $paymentData['metadata']->toArray();
        }

        try {
            $paymentHistory = PaymentHistory::create($paymentData);

            Log::info('Successfully created payment history', [
                'payment_history_id' => $paymentHistory->id,
                'user_id' => $paymentData['user_id'],
                'user_subscription_id' => $paymentData['user_subscription_id'],
                'subscription_plan_id' => $paymentData['subscription_plan_id'],
                'amount' => $paymentData['amount'],
                'status' => $paymentData['status'],
                'type' => $paymentData['type'] ?? 'unknown'
            ]);

            return $paymentHistory;
        } catch (Exception $e) {
            Log::error('Failed to create payment history', [
                'error' => $e->getMessage(),
                'data' => $paymentData,
                'sql_error' => $e instanceof \Illuminate\Database\QueryException ? $e->errorInfo : null
            ]);
            return null;
        }
    }

    /**
     * Handle invoice payment succeeded event
     */
    protected function handleInvoicePaymentSucceeded($event): void
    {
        $invoice = $event->data->object;

        Log::info('Processing invoice payment succeeded', [
            'event_id' => $event->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer,
            'subscription_id' => $invoice->subscription ?? 'none',
            'amount_paid' => isset($invoice->amount_paid) ? ($invoice->amount_paid / 100) : 'unknown'
        ]);

        // Validate required invoice data
        if (!$invoice->customer || !$invoice->id) {
            Log::error('Invoice payment succeeded with invalid data', [
                'event_id' => $event->id,
                'has_customer' => !empty($invoice->customer),
                'has_invoice_id' => !empty($invoice->id)
            ]);
            return;
        }

        DB::transaction(function () use ($event, $invoice) {
            $subscription = null;
            $subscriptionPlanId = null;

            // Find subscription if this is a subscription invoice
            if ($invoice->subscription) {
                $subscription = UserSubscription::where('stripe_subscription_id', $invoice->subscription)->first();

                if ($subscription) {
                    $subscriptionPlanId = $subscription->subscription_plan_id;

                    Log::info('Found subscription for invoice', [
                        'subscription_id' => $subscription->id,
                        'subscription_plan_id' => $subscriptionPlanId,
                        'stripe_subscription_id' => $invoice->subscription
                    ]);
                } else {
                    Log::warning('Subscription not found for invoice', [
                        'stripe_subscription_id' => $invoice->subscription,
                        'invoice_id' => $invoice->id
                    ]);
                }
            }

            $stripeUser = $this->findOrCreateStripeUser($invoice->customer);
            if (!$stripeUser) {
                Log::error('Invoice payment succeeded but no user found', [
                    'event_id' => $event->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $invoice->customer,
                    'help' => 'Create StripeUser record linking this customer to a user'
                ]);
                return;
            }

            // Get period timestamps from invoice lines if available
            $currentPeriodStart = null;
            $currentPeriodEnd = null;
            $nextPaymentDate = null;

            if (!empty($invoice->lines->data)) {
                $firstLine = $invoice->lines->data[0];
                if (isset($firstLine->period)) {
                    $currentPeriodStart = $this->safeCreateFromTimestamp($firstLine->period->start);
                    $currentPeriodEnd = $this->safeCreateFromTimestamp($firstLine->period->end);
                    $nextPaymentDate = $currentPeriodEnd; // Next payment typically at period end
                }
            }

            // If subscription exists, use its period data as fallback
            if ($subscription && (!$currentPeriodStart || !$currentPeriodEnd)) {
                $currentPeriodStart = $subscription->current_period_start;
                $currentPeriodEnd = $subscription->current_period_end;
                $nextPaymentDate = $subscription->next_payment_date;
            }

            $paymentData = [
                'user_id' => $stripeUser->user_id,
                'user_subscription_id' => $subscription ? $subscription->id : null,
                'subscription_plan_id' => $subscriptionPlanId,
                'stripe_customer_id' => $invoice->customer,
                'stripe_subscription_id' => $invoice->subscription,
                'stripe_invoice_id' => $invoice->id,
                'stripe_payment_intent_id' => $invoice->payment_intent ?? null,
                'type' => $subscription ? 'subscription' : 'one_time',
                'status' => 'succeeded',
                'amount' => isset($invoice->amount_paid) ? ($invoice->amount_paid / 100) : 0,
                'currency' => $invoice->currency ?? 'usd',
                'payment_date' => now(),
                'description' => $invoice->description ?? ($subscription ? 'Subscription payment' : 'Payment'),
                'metadata' => !empty($invoice->metadata) ? $invoice->metadata : null,
                'current_period_start' => $currentPeriodStart,
                'current_period_end' => $currentPeriodEnd,
                'next_payment_date' => $nextPaymentDate,
            ];

            $this->createPaymentHistory($paymentData);
        });
    }

    /**
     * Handle invoice payment failed event
     */
    protected function handleInvoicePaymentFailed($event): void
    {
        $invoice = $event->data->object;

        // Validate required invoice data
        if (!$invoice->customer || !$invoice->id) {
            Log::error('Invoice payment failed with invalid data', [
                'event_id' => $event->id,
                'has_customer' => !empty($invoice->customer),
                'has_invoice_id' => !empty($invoice->id)
            ]);
            return;
        }

        DB::transaction(function () use ($event, $invoice) {
            $subscription = null;
            $subscriptionPlanId = null;

            if ($invoice->subscription) {
                $subscription = UserSubscription::where('stripe_subscription_id', $invoice->subscription)->first();
                if ($subscription) {
                    $subscriptionPlanId = $subscription->subscription_plan_id;
                }
            }

            $stripeUser = $this->findOrCreateStripeUser($invoice->customer);
            if (!$stripeUser) {
                Log::error('Invoice payment failed but no user found', [
                    'event_id' => $event->id,
                    'invoice_id' => $invoice->id,
                    'customer_id' => $invoice->customer
                ]);
                return;
            }

            // Get period timestamps
            $currentPeriodStart = null;
            $currentPeriodEnd = null;
            $nextPaymentDate = null;

            if (!empty($invoice->lines->data)) {
                $firstLine = $invoice->lines->data[0];
                if (isset($firstLine->period)) {
                    $currentPeriodStart = $this->safeCreateFromTimestamp($firstLine->period->start);
                    $currentPeriodEnd = $this->safeCreateFromTimestamp($firstLine->period->end);
                    $nextPaymentDate = $currentPeriodEnd;
                }
            }

            // Use subscription period data as fallback
            if ($subscription && (!$currentPeriodStart || !$currentPeriodEnd)) {
                $currentPeriodStart = $subscription->current_period_start;
                $currentPeriodEnd = $subscription->current_period_end;
                $nextPaymentDate = $subscription->next_payment_date;
            }

            $paymentData = [
                'user_id' => $stripeUser->user_id,
                'user_subscription_id' => $subscription ? $subscription->id : null,
                'subscription_plan_id' => $subscriptionPlanId,
                'stripe_customer_id' => $invoice->customer,
                'stripe_subscription_id' => $invoice->subscription,
                'stripe_invoice_id' => $invoice->id,
                'stripe_payment_intent_id' => $invoice->payment_intent ?? null,
                'type' => $subscription ? 'subscription' : 'one_time',
                'status' => 'failed',
                'amount' => isset($invoice->amount_due) ? ($invoice->amount_due / 100) : 0,
                'currency' => $invoice->currency ?? 'usd',
                'payment_date' => now(),
                'description' => $invoice->description ?? 'Failed payment',
                'failure_reason' => 'Invoice payment failed',
                'metadata' => !empty($invoice->metadata) ? $invoice->metadata : null,
                'current_period_start' => $currentPeriodStart,
                'current_period_end' => $currentPeriodEnd,
                'next_payment_date' => $nextPaymentDate,
            ];

            $this->createPaymentHistory($paymentData);
        });
    }

    /**
     * Handle payment intent succeeded event
     */
    protected function handlePaymentIntentSucceeded($event): void
    {
        try {
            $paymentData = [
                'data' => [
                    'object' => $event->data->object->toArray()
                ]
            ];

            $result = $this->subscriptionService->handlePaymentSuccess($paymentData);

            if (!$result['success']) {
                Log::warning('Payment intent service failed, using fallback', [
                    'event_id' => $event->id,
                    'error' => $result['error']
                ]);

                // Fallback: create payment history directly
                $this->handlePaymentIntentSucceededFallback($event);
            } else {
                Log::info('Payment intent handled successfully by service', [
                    'event_id' => $event->id
                ]);
            }
        } catch (Exception $e) {
            Log::warning('Payment intent service exception, using fallback', [
                'event_id' => $event->id,
                'error' => $e->getMessage()
            ]);

            // Fallback: create payment history directly
            $this->handlePaymentIntentSucceededFallback($event);
        }
    }

    /**
     * Fallback handler for payment intent succeeded with improved subscription detection
     */
    protected function handlePaymentIntentSucceededFallback($event): void
    {
        $paymentIntent = $event->data->object;

        if (!$paymentIntent->customer || !$paymentIntent->id) {
            Log::error('Payment intent succeeded with invalid data', [
                'event_id' => $event->id,
                'has_customer' => !empty($paymentIntent->customer),
                'has_payment_intent_id' => !empty($paymentIntent->id)
            ]);
            return;
        }

        DB::transaction(function () use ($event, $paymentIntent) {
            $stripeUser = $this->findOrCreateStripeUser($paymentIntent->customer);

            if (!$stripeUser) {
                Log::error('Payment intent succeeded but no user found', [
                    'event_id' => $event->id,
                    'payment_intent_id' => $paymentIntent->id,
                    'customer_id' => $paymentIntent->customer
                ]);
                return;
            }

            // Multiple strategies to find associated subscription
            $subscription = null;
            $subscriptionPlanId = null;
            $currentPeriodStart = null;
            $currentPeriodEnd = null;
            $nextPaymentDate = null;

            // Strategy 1: Check if invoice exists and has subscription
            if (!empty($paymentIntent->invoice)) {
                try {
                    $stripe = new \Stripe\StripeClient(config('stripe-subscription-manager.secret'));
                    $invoice = $stripe->invoices->retrieve($paymentIntent->invoice);
                    if ($invoice->subscription) {
                        $subscription = UserSubscription::where('stripe_subscription_id', $invoice->subscription)->first();
                        if ($subscription) {
                            $subscriptionPlanId = $subscription->subscription_plan_id;
                            $currentPeriodStart = $subscription->current_period_start;
                            $currentPeriodEnd = $subscription->current_period_end;
                            $nextPaymentDate = $subscription->next_payment_date;

                            Log::info('Found subscription via invoice', [
                                'payment_intent_id' => $paymentIntent->id,
                                'subscription_id' => $subscription->id,
                                'stripe_subscription_id' => $invoice->subscription
                            ]);
                        }
                    }
                } catch (Exception $e) {
                    Log::warning('Could not retrieve invoice for payment intent', [
                        'payment_intent_id' => $paymentIntent->id,
                        'invoice_id' => $paymentIntent->invoice,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            // Strategy 2: Check metadata for subscription information
            if (!$subscription && !empty($paymentIntent->metadata)) {
                if (!empty($paymentIntent->metadata->subscription_id)) {
                    $subscription = UserSubscription::where('stripe_subscription_id', $paymentIntent->metadata->subscription_id)->first();
                } elseif (!empty($paymentIntent->metadata->user_subscription_id)) {
                    $subscription = UserSubscription::find($paymentIntent->metadata->user_subscription_id);
                }

                if ($subscription) {
                    $subscriptionPlanId = $subscription->subscription_plan_id;
                    $currentPeriodStart = $subscription->current_period_start;
                    $currentPeriodEnd = $subscription->current_period_end;
                    $nextPaymentDate = $subscription->next_payment_date;

                    Log::info('Found subscription via metadata', [
                        'payment_intent_id' => $paymentIntent->id,
                        'subscription_id' => $subscription->id
                    ]);
                }
            }

            // Strategy 3: Find most recent active subscription for this user
            if (!$subscription) {
                $subscription = UserSubscription::where('user_id', $stripeUser->user_id)
                    ->where('stripe_customer_id', $paymentIntent->customer)
                    ->whereIn('status', ['active', 'trialing', 'past_due'])
                    ->orderBy('created_at', 'desc')
                    ->first();

                if ($subscription) {
                    $subscriptionPlanId = $subscription->subscription_plan_id;
                    $currentPeriodStart = $subscription->current_period_start;
                    $currentPeriodEnd = $subscription->current_period_end;
                    $nextPaymentDate = $subscription->next_payment_date;

                    Log::info('Found subscription via user lookup', [
                        'payment_intent_id' => $paymentIntent->id,
                        'subscription_id' => $subscription->id,
                        'user_id' => $stripeUser->user_id
                    ]);
                }
            }

            // Strategy 4: Check for subscription created around the same time (within 5 minutes)
            if (!$subscription) {
                $timeWindow = Carbon::createFromTimestamp($paymentIntent->created);
                $subscription = UserSubscription::where('user_id', $stripeUser->user_id)
                    ->where('stripe_customer_id', $paymentIntent->customer)
                    ->whereBetween('created_at', [
                        $timeWindow->copy()->subMinutes(5),
                        $timeWindow->copy()->addMinutes(5)
                    ])
                    ->first();

                if ($subscription) {
                    $subscriptionPlanId = $subscription->subscription_plan_id;
                    $currentPeriodStart = $subscription->current_period_start;
                    $currentPeriodEnd = $subscription->current_period_end;
                    $nextPaymentDate = $subscription->next_payment_date;

                    Log::info('Found subscription via time window lookup', [
                        'payment_intent_id' => $paymentIntent->id,
                        'subscription_id' => $subscription->id,
                        'time_window' => $timeWindow->toDateTimeString()
                    ]);
                }
            }

            // Determine payment type
            $paymentType = $subscription ? 'subscription' : 'one_time';

            // Log the final result
            if (!$subscription) {
                Log::warning('No subscription found for payment intent - treating as one-time payment', [
                    'payment_intent_id' => $paymentIntent->id,
                    'customer_id' => $paymentIntent->customer,
                    'user_id' => $stripeUser->user_id
                ]);
            }

            $paymentData = [
                'user_id' => $stripeUser->user_id,
                'user_subscription_id' => $subscription ? $subscription->id : null,
                'subscription_plan_id' => $subscriptionPlanId,
                'stripe_payment_intent_id' => $paymentIntent->id,
                'stripe_customer_id' => $paymentIntent->customer,
                'stripe_invoice_id' => $paymentIntent->invoice ?? null,
                'type' => $paymentType,
                'status' => 'succeeded',
                'amount' => isset($paymentIntent->amount) ? ($paymentIntent->amount / 100) : 0,
                'currency' => $paymentIntent->currency ?? 'usd',
                'payment_date' => now(),
                'description' => $paymentIntent->description ?? ($subscription ? 'Subscription payment' : 'One-time payment'),
                'metadata' => !empty($paymentIntent->metadata) ? $paymentIntent->metadata : null,
                'current_period_start' => $currentPeriodStart,
                'current_period_end' => $currentPeriodEnd,
                'next_payment_date' => $nextPaymentDate,
            ];

            $this->createPaymentHistory($paymentData);
        });
    }

    /**
     * Handle payment intent failed event
     */
    protected function handlePaymentIntentFailed($event): void
    {
        $paymentIntent = $event->data->object;

        // Validate required payment intent data
        if (!$paymentIntent->customer || !$paymentIntent->id) {
            Log::error('Payment intent failed with invalid data', [
                'event_id' => $event->id,
                'has_customer' => !empty($paymentIntent->customer),
                'has_payment_intent_id' => !empty($paymentIntent->id)
            ]);
            return;
        }

        DB::transaction(function () use ($event, $paymentIntent) {
            $stripeUser = $this->findOrCreateStripeUser($paymentIntent->customer);

            if (!$stripeUser) {
                Log::error('Payment intent failed but no user found', [
                    'event_id' => $event->id,
                    'payment_intent_id' => $paymentIntent->id,
                    'customer_id' => $paymentIntent->customer
                ]);
                return;
            }

            $paymentData = [
                'user_id' => $stripeUser->user_id,
                'stripe_payment_intent_id' => $paymentIntent->id,
                'stripe_customer_id' => $paymentIntent->customer,
                'type' => 'one_time',
                'status' => 'failed',
                'amount' => isset($paymentIntent->amount) ? ($paymentIntent->amount / 100) : 0,
                'currency' => $paymentIntent->currency ?? 'usd',
                'payment_date' => now(),
                'failure_reason' => isset($paymentIntent->last_payment_error->message)
                    ? $paymentIntent->last_payment_error->message
                    : 'Payment failed',
                'description' => $paymentIntent->description ?? 'Failed payment',
                'metadata' => !empty($paymentIntent->metadata) ? $paymentIntent->metadata : null,
            ];

            $this->createPaymentHistory($paymentData);
        });
    }

    /**
     * Handle customer created event
     */
    protected function handleCustomerCreated($event): void
    {
        $customer = $event->data->object;

        // Try to create StripeUser if we can match by email
        $stripeUser = $this->findOrCreateStripeUser($customer->id, $customer);

        Log::info('Customer created webhook processed', [
            'customer_id' => $customer->id,
            'email' => $customer->email,
            'created_stripe_user' => $stripeUser ? $stripeUser->id : null
        ]);
    }

    /**
     * Handle customer updated event
     */
    protected function handleCustomerUpdated($event): void
    {
        $customer = $event->data->object;
        $stripeUser = StripeUser::where('stripe_customer_id', $customer->id)->first();

        if (!$stripeUser) {
            // Try to create StripeUser if we can match by email
            $stripeUser = $this->findOrCreateStripeUser($customer->id, $customer);

            if (!$stripeUser && config('app.debug')) {
                Log::info('Customer updated but no local record found or created', [
                    'customer_id' => $customer->id,
                    'email' => $customer->email ?? 'none'
                ]);
            }
            return;
        }

        DB::transaction(function () use ($event, $customer, $stripeUser) {
            try {
                $stripeUser->update([
                    'customer_email' => $customer->email,
                    'customer_name' => $customer->name,
                    'customer_phone' => $customer->phone,
                    'last_synced_at' => now(),
                ]);

                Log::info('Customer updated successfully', [
                    'event_id' => $event->id,
                    'customer_id' => $customer->id
                ]);
            } catch (Exception $e) {
                Log::error('Failed to update customer', [
                    'event_id' => $event->id,
                    'customer_id' => $customer->id,
                    'error' => $e->getMessage()
                ]);
                throw $e;
            }
        });
    }

    /**
     * Handle payment method attached event
     */
    protected function handlePaymentMethodAttached($event): void
    {
        $paymentMethod = $event->data->object;
        $stripeUser = StripeUser::where('stripe_customer_id', $paymentMethod->customer)->first();

        if (!$stripeUser) {
            Log::warning('Payment method attached but no StripeUser found', [
                'event_id' => $event->id,
                'customer_id' => $paymentMethod->customer,
                'payment_method_id' => $paymentMethod->id
            ]);
            return;
        }

        DB::transaction(function () use ($event, $paymentMethod, $stripeUser) {
            try {
                $paymentMethods = $stripeUser->getPaymentMethods();

                // Check if payment method already exists
                $existingIndex = array_search($paymentMethod->id, array_column($paymentMethods, 'id'));
                if ($existingIndex === false) {
                    $paymentMethods[] = [
                        'id' => $paymentMethod->id,
                        'type' => $paymentMethod->type,
                        'card' => $paymentMethod->card ?? null,
                        'created' => now()->toISOString(),
                    ];
                }

                $stripeUser->update([
                    'payment_methods' => $paymentMethods,
                    'default_payment_method' => $stripeUser->default_payment_method ?? $paymentMethod->id,
                    'last_synced_at' => now(),
                ]);

                Log::info('Payment method attached successfully', [
                    'event_id' => $event->id,
                    'payment_method_id' => $paymentMethod->id
                ]);
            } catch (Exception $e) {
                Log::error('Failed to update payment methods', [
                    'event_id' => $event->id,
                    'payment_method_id' => $paymentMethod->id,
                    'error' => $e->getMessage()
                ]);
                throw $e;
            }
        });
    }

    /**
     * Handle setup intent succeeded event
     */
    protected function handleSetupIntentSucceeded($event): void
    {
        $setupIntent = $event->data->object;

        if (!$setupIntent->customer || !$setupIntent->payment_method) {
            return;
        }

        $stripeUser = StripeUser::where('stripe_customer_id', $setupIntent->customer)->first();

        if (!$stripeUser) {
            Log::warning('Setup intent succeeded but no StripeUser found', [
                'event_id' => $event->id,
                'customer_id' => $setupIntent->customer
            ]);
            return;
        }

        DB::transaction(function () use ($event, $setupIntent, $stripeUser) {
            try {
                $stripeUser->update([
                    'default_payment_method' => $setupIntent->payment_method,
                    'last_synced_at' => now(),
                ]);

                Log::info('Setup intent succeeded, updated default payment method', [
                    'event_id' => $event->id,
                    'setup_intent_id' => $setupIntent->id
                ]);
            } catch (Exception $e) {
                Log::error('Failed to update default payment method', [
                    'event_id' => $event->id,
                    'setup_intent_id' => $setupIntent->id,
                    'error' => $e->getMessage()
                ]);
                throw $e;
            }
        });
    }

    /**
     * Handle checkout session completed event
     */
    protected function handleCheckoutSessionCompleted($event): void
    {
        $session = $event->data->object;

        Log::info('Checkout session completed', [
            'session_id' => $session->id,
            'payment_status' => $session->payment_status,
            'customer_id' => $session->customer ?? 'none',
            'subscription_id' => $session->subscription ?? 'none',
            'has_metadata' => !empty($session->metadata)
        ]);

        // Extract metadata if available - this might help with user linking
        if (!empty($session->metadata)) {
            $userId = $session->metadata->user_id ?? null;
            $planId = $session->metadata->plan_id ?? null;

            if ($userId && $session->customer) {
                // Try to create StripeUser record if missing
                $stripeUser = StripeUser::where('stripe_customer_id', $session->customer)->first();
                if (!$stripeUser) {
                    $userModel = config('auth.providers.users.model', 'App\Models\User');
                    $user = $userModel::find($userId);

                    if ($user) {
                        try {
                            StripeUser::create([
                                'user_id' => $userId,
                                'stripe_customer_id' => $session->customer,
                                'customer_email' => $session->customer_details->email ?? $user->email,
                                'customer_name' => $session->customer_details->name ?? $user->name,
                                'is_active' => true,
                                'last_synced_at' => now(),
                            ]);

                            Log::info('Created StripeUser from checkout session metadata', [
                                'user_id' => $userId,
                                'customer_id' => $session->customer,
                                'session_id' => $session->id
                            ]);
                        } catch (Exception $e) {
                            Log::error('Failed to create StripeUser from checkout session', [
                                'error' => $e->getMessage(),
                                'user_id' => $userId,
                                'customer_id' => $session->customer
                            ]);
                        }
                    }
                }
            }
        }
    }

    /**
     * Handle charge succeeded event
     */
    protected function handleChargeSucceeded($event): void
    {
        // Only log in debug mode - payment_intent.succeeded handles the main logic
        if (config('app.debug')) {
            $charge = $event->data->object;
            Log::info('Charge succeeded', [
                'charge_id' => $charge->id,
                'amount' => $charge->amount / 100,
                'customer_id' => $charge->customer ?? 'none',
                'payment_intent' => $charge->payment_intent ?? 'none'
            ]);
        }
    }
}
