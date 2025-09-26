<?php

namespace Rsp\StripeSubscriptionManager\Providers;

use Illuminate\Support\ServiceProvider;
use Rsp\StripeSubscriptionManager\Services\StripeService;

class StripeSubscriptionManagerServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        // Merge package config
        $this->mergeConfigFrom(__DIR__ . '/../../config/stripe-subscription-manager.php', 'stripe-subscription-manager');

        // Register StripeService
        $this->app->singleton(StripeService::class, function ($app) {
            return new StripeService();
        });

        // Register SubscriptionService
        $this->app->singleton(\Rsp\StripeSubscriptionManager\Services\SubscriptionService::class, function ($app) {
            return new \Rsp\StripeSubscriptionManager\Services\SubscriptionService($app->make(StripeService::class));
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Load migrations
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');

        // Load routes only when running in web context
        if ($this->app->runningInConsole() === false) {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/api.php');
        }

        // Publish config
        $this->publishes([
            __DIR__ . '/../../config/stripe-subscription-manager.php' => config_path('stripe-subscription-manager.php'),
        ], 'stripe-config');

        // Publish migrations
        $this->publishes([
            __DIR__ . '/../../database/migrations' => database_path('migrations'),
        ], 'stripe-migrations');

        // Publish the plan management controller
        $this->publishes([
            __DIR__ . '/../../publishable/PlanManagementController.php' => app_path('Http/Controllers/PlanManagementController.php'),
        ], 'stripe-controller');

        // Publish example controller
        $this->publishes([
            __DIR__ . '/../../publishable/ExampleSubscriptionController.php' => app_path('Http/Controllers/ExampleSubscriptionController.php'),
        ], 'stripe-example');
    }
}
