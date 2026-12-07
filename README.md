# ITMOSOFT Laravel Subscriptions

Gateway-agnostic subscription plans, lifecycle management, payment-confirmed recurring billing, Stripe webhook reconciliation, and subscription-level saved payment method management for Laravel 12 and 13.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- A database supported by Laravel migrations
- `itmosoft/laravel-money`
- `itmosoft/laravel-payments`

> **Stripe saved-payment-method compatibility:** The SetupIntent and saved-card features in this package require the Stripe SetupIntent and PaymentMethod APIs from the Payments Phase 6A implementation. The published `itmosoft/laravel-payments` v1.2.0 does not include those methods. Use a Payments release that includes Phase 6A before calling the saved-payment-method APIs. Do not assume that the broad Composer constraint alone guarantees those methods exist.

## Installation

```bash
composer require itmosoft/laravel-subscriptions
php artisan vendor:publish --tag=subscriptions-config
php artisan vendor:publish --tag=subscriptions-migrations
php artisan migrate
```

## Subscription lifecycle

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

$subscription = app(SubscriptionManager::class)->start(
    $user,
    $plan,
    now()->addDays(14),
);
```

## Payment-confirmed recurring billing

The package provides a `SubscriptionPaymentCollector` contract. Bind an implementation that calls the selected provider and records the resulting payment through `itmosoft/laravel-payments` before returning a successful result.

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
        // Call the configured provider using $attempt->idempotency_key.
        // Record the verified result through the Payments package.
        // Never return successful=true before collection is confirmed.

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

// Register in an application service provider:
$this->app->bind(
    SubscriptionPaymentCollector::class,
    AppSubscriptionPaymentCollector::class,
);
```

Create and collect a due renewal:

```php
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;

$billing = app(SubscriptionBillingManager::class);

$attempt = $billing->createAttempt(
    $subscription,
    'subscription-'.$subscription->id.'-period-'.$subscription->current_period_ends_at->timestamp,
);

$attempt = $billing->collect($attempt);
```

Use a deterministic idempotency key for the subscription billing period. Reuse the same attempt and key when recovering an uncertain provider request. For a definitive decline, wait until `next_retry_at`, then create a retry attempt with a fresh provider idempotency key by using `createRetryAttempt()`.

A successful result must contain the exact attempted minor-unit amount, matching currency, and a local Payments ledger reference. Uncertain outcomes, amount/currency mismatches, and missing ledger references are held for manual review. The subscription period advances only after confirmed success, and a repeated successful call does not advance it twice.

## Stripe PaymentIntent webhook reconciliation

`StripeSubscriptionWebhookHandler` verifies Stripe signatures through the Payments package verifier and reconciles PaymentIntent events against subscription billing attempts.

Supported event types include:

- `payment_intent.succeeded`
- `payment_intent.payment_failed`
- `payment_intent.processing`
- `payment_intent.requires_action`

The handler correlates events through the `subscription_id` and `billing_attempt_id` metadata, validates the payment and ledger references, and uses the existing webhook inbox for duplicate detection.

See [`docs/PHASE_05C_STRIPE_WEBHOOKS.md`](docs/PHASE_05C_STRIPE_WEBHOOKS.md) for route integration and operational details.

## Stripe SetupIntents and saved payment methods

Version 1.4.0 adds subscription-facing saved-card management. The package uses the existing provider customer and payment-method reference fields; no additional migration is required.

### Begin card setup

The subscription must already be persisted and have a Stripe customer reference saved in `provider_customer_reference`.

```php
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentMethodManager;

$methods = app(StripeSubscriptionPaymentMethodManager::class);

$setup = $methods->beginSetup($subscription);

// Send this value to the authenticated frontend Stripe.js flow.
// Do not log or expose it to unrelated users.
$clientSecret = $setup->gatewayResult->data['client_secret'] ?? null;
```

The SetupIntent is created with `usage=off_session` and `payment_method_types=['card']`. Its identifier is stored as pending subscription metadata. The customer is read from the persisted subscription, not from browser input.

### Handle SetupIntent webhooks

Register an application route that passes the unmodified request body and the `Stripe-Signature` header to the handler:

```php
use Illuminate\Http\Request;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionSetupWebhookHandler;

Route::post('/webhooks/stripe/subscription-setup', function (
    Request $request,
    StripeSubscriptionSetupWebhookHandler $handler,
) {
    $result = $handler->handle(
        $request->getContent(),
        (string) $request->header('Stripe-Signature'),
    );

    return response()->json(['status' => $result->status]);
});
```

Configure the Stripe webhook signing secret in the Payments package configuration. The handler verifies the signature before processing the event and handles:

- `setup_intent.succeeded`
- `setup_intent.setup_failed`

A saved payment method is persisted only after the verified webhook is correlated to the pending SetupIntent and a server-side PaymentMethod retrieval confirms that it belongs to the subscription's Stripe customer and is a card.

### List and remove saved cards

```php
$methods = app(StripeSubscriptionPaymentMethodManager::class);

// The subscription's Stripe customer is used for this request.
$result = $methods->listSavedPaymentMethods($subscription);

// Only the currently saved method on this subscription can be removed.
$result = $methods->removeSavedPaymentMethod(
    $subscription,
    $subscription->provider_payment_method_reference,
);
```

To cancel an outstanding setup flow:

```php
$result = app(StripeSubscriptionPaymentMethodManager::class)
    ->cancelPendingSetup($subscription);
```

### Security requirements

- Authenticate the customer and authorize access to the subscription in your application before invoking these methods.
- Never trust a browser-supplied Stripe customer ID or PaymentMethod ID as proof of ownership.
- Do not mark a payment method as saved from a browser redirect or client callback. The verified SetupIntent webhook is authoritative.
- Keep Stripe secret keys and webhook signing secrets server-side.
- Do not log SetupIntent client secrets or full payment method payloads.
- Use HTTPS for webhook endpoints and configure the exact webhook signing secret for the endpoint.

## Provider references

Subscriptions can store these provider references:

- `provider`
- `provider_customer_reference`
- `provider_subscription_reference`
- `provider_payment_method_reference`

These are external identifiers, not credentials. Store secrets in your application's secret manager or environment configuration.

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

The application scheduler or queue worker is responsible for selecting due failed attempts. For a definitive failure, call `createRetryAttempt($failedAttempt, $newIdempotencyKey)` and then `collect()` on the new attempt. For an uncertain outcome, retry the same attempt using the same key. Do not report an unknown provider outcome as a definitive decline.

## Important compatibility and scope notes

- Direct `SubscriptionManager::renew()` is blocked. Use `SubscriptionBillingManager` and a successful payment result.
- `SubscriptionManager::start()` retains its existing behavior and creates an active subscription immediately when no trial is supplied. Applications requiring an initial charge before activation should implement a separate signup/activation workflow.
- Plan and billing-attempt amounts are integer minor units. Use `itmosoft/laravel-money` for currency precision and explicit conversion; do not assume every currency has two decimal places.
- The collector must record the payment through `itmosoft/laravel-payments` and return its local reference.
- Subscription invoices, proration, metered usage, tax calculation, dunning communications, and automatic scheduler registration are outside this package's current scope.
- Stripe saved-card methods require a Payments version containing the Phase 6A SetupIntent and PaymentMethod API methods.

## Tests

```bash
composer validate --strict
composer install
composer test
```

## License

MIT.
