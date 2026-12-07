# ITMOSOFT Laravel Subscriptions

Gateway-agnostic subscription plans, lifecycle management and payment-confirmed recurring billing for Laravel 12 and 13.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- A database supported by Laravel migrations

## Installation

```bash
composer require itmosoft/laravel-subscriptions
php artisan vendor:publish --tag=subscriptions-config
php artisan vendor:publish --tag=subscriptions-migrations
php artisan migrate
```

## Existing lifecycle API

Plans store `amount` as an integer in minor currency units. Subscribers must be persisted Eloquent models.

```php
use ItmoSoft\Subscriptions\Models\SubscriptionPlan;
use ItmoSoft\Subscriptions\Services\SubscriptionManager;

$plan = SubscriptionPlan::create([
    'name' => 'Pro Monthly',
    'slug' => 'pro-monthly',
    'amount' => 2900,
    'currency' => 'USD',
    'interval' => 'month',
    'interval_count' => 1,
    'is_active' => true,
]);

$subscription = app(SubscriptionManager::class)->start($user, $plan, now()->addDays(14));
```

## Payment-confirmed billing

Phase 5 introduces a collector contract. Your application binds an implementation that calls the selected payment provider and records the resulting payment in `itmosoft/laravel-payments` before returning a successful result.

```php
use ItmoSoft\Subscriptions\Contracts\SubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\DTO\BillingResult;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;

final class AppSubscriptionPaymentCollector implements SubscriptionPaymentCollector
{
    public function collect(
        Subscription $subscription,
        SubscriptionBillingAttempt $attempt,
        array $context = [],
    ): BillingResult {
        // Call your gateway adapter using $attempt->idempotency_key.
        // Record the verified result through the Payments package.
        // Do not return successful=true until money collection is confirmed.

        return new BillingResult(
            successful: true,
            status: 'succeeded',
            amountMinor: $attempt->amount_minor,
            currency: $attempt->currency,
            paymentReference: 'payments:LOCAL_PAYMENT_ID',
            gatewayReference: 'provider_transaction_reference',
        );
    }
}

// Register in a service provider:
$this->app->bind(SubscriptionPaymentCollector::class, AppSubscriptionPaymentCollector::class);
```

Create and execute a due renewal:

```php
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;

$billing = app(SubscriptionBillingManager::class);
$attempt = $billing->createAttempt(
    $subscription,
    'subscription-'.$subscription->id.'-period-'.$subscription->current_period_ends_at->timestamp,
);

$attempt = $billing->collect($attempt);
```

The initial idempotency key must be deterministic for the subscription billing period. Reuse the same attempt and key when retrying an uncertain provider request (for example, a timeout where the provider outcome is unknown). For a definitive decline, wait until `next_retry_at`, then create a new billing attempt with a fresh provider idempotency key using `createRetryAttempt()`. The collector must pass the attempt key through to the provider and avoid duplicate payment records.

A successful result must include the exact attempted minor-unit amount, matching currency and a local Payments ledger reference. The billing manager will send pending/unknown provider outcomes, amount/currency mismatches and missing ledger references to `review_required` for manual reconciliation (not automatic retry), record definitive failures, and advance the subscription period only after confirmed success. A repeated successful call does not advance the period twice.

## Webhook inbox

Verify the provider signature before calling this API:

```php
$event = $billing->recordWebhook(
    provider: 'stripe',
    eventId: $verifiedEventId,
    eventType: $verifiedEventType,
    payload: $verifiedPayload,
    attemptId: $attemptId,
);

// Apply the event idempotently, then:
$billing->markWebhookProcessed($event);
```

The `(provider, event_id)` unique key prevents duplicate inbox records. This package stores events but does not itself verify provider signatures or infer provider-specific event meanings. Webhook handlers must reconcile the provider event with the local payment result before changing billing state.

## Stripe subscription webhook reconciliation (Phase 5C)

The package provides `StripeSubscriptionWebhookHandler`, which reuses the Payments package's `StripeWebhookSignatureVerifier`, correlates Stripe PaymentIntent events through the `subscription_id` and `billing_attempt_id` metadata, updates the Payments ledger through `PaymentManager`, and reconciles the billing attempt. See [`docs/PHASE_05C_STRIPE_WEBHOOKS.md`](docs/PHASE_05C_STRIPE_WEBHOOKS.md) for the application route, supported event types, and operational behavior.

## Provider references

Subscriptions now support:
- `provider`
- `provider_customer_reference`
- `provider_subscription_reference`
- `provider_payment_method_reference`

These are external references, not credentials. Store secrets in your application's secret manager or environment configuration.

## Retry configuration

```php
// config/subscriptions.php
'billing' => [
    'max_attempts' => 5,
    'retry_delay_minutes' => 60,
    'max_retry_delay_minutes' => 10080,
    'processing_lease_minutes' => 10,
],
```

The package records `next_retry_at`; your application scheduler/queue worker is responsible for selecting due failed attempts. For a definitive failure, call `createRetryAttempt($failedAttempt, $newIdempotencyKey)` and then `collect()` on the new attempt. For an uncertain outcome (the provider may have charged but the response was lost), the collector should throw an exception so the attempt is marked for same-key recovery; retry the same attempt using the same key. Do not report an unknown provider outcome as a definitive decline; return a `pending`/`unknown` result so it is held for reconciliation. A stale `processing` attempt can be reclaimed after the configured lease, again with the same key. The maximum attempt count applies across all attempts for one billing period.

## Important compatibility and safety notes

- **Direct `SubscriptionManager::renew()` is now blocked.** Use `SubscriptionBillingManager` and a successful payment result. This is an intentional safety change because the previous method could renew a paid subscription without collecting money.
- `SubscriptionManager::start()` retains its existing behavior and creates an active subscription immediately when no trial is supplied. Applications requiring an initial charge before activation should use a separate signup/activation workflow; this phase focuses on recurring renewal.
- Plan and billing-attempt amounts are integer minor units. The Payments ledger currently accepts decimal amounts and uses two-decimal arithmetic. Your collector must use `itmosoft/laravel-money` currency precision and explicit conversion; never assume every currency has two decimal places.
- The collector must record the payment through `itmosoft/laravel-payments` and return its local reference. This package does not make provider HTTP requests itself.
- The package does not currently create subscription invoices. `laravel-invoices` requires an `order_id`; subscription invoice issuance needs a deliberate invoice-domain extension or an order/invoice integration contract, not a fabricated order ID.
- Provider webhook signature verification, dunning communications, proration, metered usage, tax calculation and automatic scheduler registration are outside this phase.
- For production, use a queue worker, provider-side idempotency, monitoring and reconciliation for uncertain outcomes.

## Tests

```bash
composer validate --strict
composer install
composer test
```

## License

MIT.
