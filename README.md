# ITMOSOFT Laravel Subscriptions

Gateway-agnostic subscription plans, lifecycle management, payment-confirmed recurring billing, Stripe PaymentIntent webhook reconciliation, and subscription-level saved payment method management for Laravel 12 and 13.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- `itmosoft/laravel-money:^1.0.2`
- `itmosoft/laravel-payments:^1.3`

## Installation and upgrade

```bash
composer require itmosoft/laravel-subscriptions
composer update itmosoft/laravel-payments
php artisan vendor:publish --tag=subscriptions-config
php artisan vendor:publish --tag=subscriptions-migrations
php artisan migrate
```

## Subscription lifecycle

Plans store amounts as integer minor currency units. Subscribers must be persisted Eloquent models.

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

## Stripe recurring billing

The package includes `StripeSubscriptionPaymentCollector`. Bind it to the collector contract when Stripe is the recurring-payment provider for the application. For example, in your application's service provider:

```php
use ItmoSoft\Subscriptions\Contracts\SubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentCollector;

public function register(): void
{
    $this->app->bind(SubscriptionPaymentCollector::class, StripeSubscriptionPaymentCollector::class);
}
```

The collector:

- Reads the Stripe customer and saved PaymentMethod references from the persisted subscription.
- Creates one local Payments ledger record per billing attempt and stores its ID on the attempt in the same database transaction.
- Calls Stripe PaymentIntents with `off_session=true`, `confirm=true`, and automatic capture.
- Reuses the billing attempt's idempotency key for uncertain/retryable provider outcomes.
- Treats Stripe HTTP 402 as a definitive payment decline. A definitive retry must use `createRetryAttempt()` and a fresh idempotency key.
- Does not treat pending, processing, or action-required responses as successful collection.
- Returns success only after Stripe confirms capture and the local Payments ledger is recorded.

Create and collect an attempt from application-owned scheduler/job code:

```php
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;

$billing = app(SubscriptionBillingManager::class);

$attempt = $billing->createAttempt(
    $subscription,
    "subscription:{$subscription->getKey()}:period:{$subscription->next_billing_at->timestamp}",
);

$attempt = $billing->collect($attempt);
```

Use a deterministic key for each subscription billing period. Do not generate a new key when recovering an uncertain provider request.

A definitive failed attempt can be retried after `next_retry_at`:

```php
$retry = $billing->createRetryAttempt($failedAttempt, $newUniqueIdempotencyKey);
$retry = $billing->collect($retry);
```

The application remains responsible for scheduling due subscriptions, dispatching collection jobs, and deciding how to notify customers. Automatic scheduler registration and dunning communications are not provided.

### Processing leases and recovery

A collection attempt is claimed transactionally and receives a processing lease. A second worker cannot collect the same attempt while that lease is active. Once the lease expires, a worker may reclaim the same attempt; it must retain the existing provider idempotency key and local Payments ledger reference so an uncertain provider request is not turned into a new charge.

The configured `subscriptions.billing.max_attempts` value also bounds processing recoveries for an individual attempt. If the lease expires after that limit has been reached, the attempt is moved to `review_required`, with `failure_code=processing_recovery_limit_reached` and reconciliation metadata. The collector is not called again. This is intentional: the provider outcome may be unknown, so an operator must reconcile the existing provider/payment record before taking further action. Do not create a new billing attempt merely to bypass this state.

### Currency precision limitation

The current Payments ledger stores major-unit amounts to two decimal places. Recurring Stripe collection is therefore blocked for currencies with more than two fraction digits rather than silently rounding them. Zero- and two-decimal currencies are supported by this collector.

## Stripe PaymentIntent webhook reconciliation

`StripeSubscriptionWebhookHandler` verifies Stripe signatures using the Payments package verifier and reconciles PaymentIntent events against subscription billing attempts.

Forward the exact, unmodified request body and `Stripe-Signature` header to the handler. It handles `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.processing`, and `payment_intent.requires_action`.

The handler correlates subscription and billing-attempt metadata, validates customer and saved PaymentMethod references, checks amount and currency, reconciles the local Payments ledger, and advances the subscription period only after a verified successful payment. Duplicate events are protected by the subscription billing webhook inbox.

Configure the Stripe API secret and webhook signing secret in the Payments configuration. Keep both secrets server-side.

## Stripe SetupIntents and saved payment methods

Subscriptions provides subscription-level saved-card management using the SetupIntent and PaymentMethod APIs in `itmosoft/laravel-payments` v1.3.0+.

### Begin card setup

The subscription must be persisted and have a Stripe customer reference in `provider_customer_reference`.

```php
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentMethodManager;

$methods = app(StripeSubscriptionPaymentMethodManager::class);
$setup = $methods->beginSetup($subscription);
$clientSecret = $setup->gatewayResult->data['client_secret'] ?? null;
```

The SetupIntent uses `usage=off_session` and `payment_method_types=['card']`. The customer comes from the persisted subscription, not browser input. Only return the client secret to the authenticated customer who owns the subscription; never log it.

### Handle SetupIntent webhooks

Register a route that forwards the unmodified request body and `Stripe-Signature` header to `StripeSubscriptionSetupWebhookHandler`. The handler verifies the signature and handles `setup_intent.succeeded` and `setup_intent.setup_failed`.

A saved payment method is persisted only after the verified webhook matches the pending SetupIntent and server-side retrieval confirms the PaymentMethod ID, card type, and Stripe customer ownership.

**Important: return a non-2xx response when the handler returns `processing`.** This means another worker currently owns the event lease. Returning HTTP 200 would acknowledge the event to Stripe and could prevent a retry after the lease expires. For example, in `routes/api.php`:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionSetupWebhookHandler;

Route::post('/webhooks/stripe/subscriptions/setup', function (Request $request) {
    $result = app(StripeSubscriptionSetupWebhookHandler::class)->handle(
        $request->getContent(),
        (string) $request->header('Stripe-Signature', ''),
    );

    if ($result->status === 'processing') {
        return response()->json(['status' => 'processing'], 503, ['Retry-After' => '60']);
    }

    // Includes duplicate and unmatched events retained for reconciliation.
    return response()->json(['status' => $result->status], 200);
});
```

Do not decode and re-encode the request body before signature verification. Let unexpected exceptions produce a non-2xx response so Stripe can retry. Unmatched events are retained in the inbox for application-level reconciliation; they are not automatically retried by this example route.

### List, remove, and cancel

```php
$methods = app(StripeSubscriptionPaymentMethodManager::class);
$savedMethods = $methods->listSavedPaymentMethods($subscription);
$removed = $methods->removeSavedPaymentMethod($subscription, $subscription->provider_payment_method_reference);
$cancelled = $methods->cancelPendingSetup($subscription);
```

Removal is limited to the currently saved method on that subscription and includes server-side customer ownership verification. Canceling a pending setup does not clear or replace the currently saved method.

## Provider references and security

- Provider references are identifiers, not credentials.
- Authenticate the customer and authorize access to the subscription before invoking payment-method operations.
- Never trust browser-supplied Stripe customer or PaymentMethod IDs as proof of ownership.
- A browser redirect or client callback is not proof that a card has been saved; the verified SetupIntent webhook is authoritative.
- Keep Stripe secret keys and webhook signing secrets server-side.
- Do not log SetupIntent client secrets or complete payment-method payloads.
- Use HTTPS for webhook endpoints and configure the correct endpoint signing secret.

## Scope notes

Subscription invoices, proration, metered usage, tax calculation, dunning notifications, and automatic scheduler registration remain outside this package's current scope. Use the dedicated ITMOSOFT packages for those domains.

## Tests

```bash
composer validate --strict
composer dump-autoload
composer test
```

The Stripe billing integration tests use Laravel's HTTP fake against the real `StripeGateway`, the actual Payments ledger, and the subscription webhook handler. No live Stripe API request is made by the test suite.

## License

MIT.


### SetupIntent webhook processing leases

The SetupIntent webhook inbox uses a durable processing lease so two workers do not concurrently retrieve and attach the same PaymentMethod.

- The event is claimed in a short database transaction before Stripe API retrieval.
- The Stripe API request is made outside the database transaction.
- A worker that crashes leaves a lease that can be reclaimed after `subscriptions.webhooks.processing_lease_minutes`.
- A worker can complete or release only the lease token it currently owns.
- If a retryable exception occurs, the lease is released so the event can be retried.
- The final subscription PaymentMethod update and inbox completion are committed together.

Configure the lease duration with `ITMOSOFT_SUBSCRIPTIONS_WEBHOOK_PROCESSING_LEASE_MINUTES` (default: 5 minutes). Deploy the new migration before enabling this version.
