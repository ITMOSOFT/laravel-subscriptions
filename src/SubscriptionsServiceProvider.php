<?php

namespace ItmoSoft\Subscriptions;

use Illuminate\Support\ServiceProvider;
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;
use ItmoSoft\Subscriptions\Services\SubscriptionManager;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionWebhookHandler;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentMethodManager;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionSetupWebhookHandler;

class SubscriptionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/subscriptions.php', 'subscriptions');
        $this->app->singleton('subscriptions', fn () => new SubscriptionManager());
        $this->app->alias('subscriptions', SubscriptionManager::class);
        $this->app->singleton(SubscriptionBillingManager::class);
	$this->app->singleton(StripeSubscriptionWebhookHandler::class);
	$this->app->singleton(StripeSubscriptionPaymentMethodManager::class);
	$this->app->singleton(StripeSubscriptionSetupWebhookHandler::class);
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/subscriptions.php' => config_path('subscriptions.php')], 'subscriptions-config');
        $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'subscriptions-migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
