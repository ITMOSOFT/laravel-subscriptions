# ITMOSOFT Laravel Subscriptions

Gateway-agnostic subscription plans, lifecycle management, payment-confirmed recurring billing, Stripe webhook reconciliation, and subscription-level saved payment method management for Laravel 12 and 13.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- `itmosoft/laravel-money:^1.0.2`
- `itmosoft/laravel-payments:^1.2` (Stripe SetupIntent and PaymentMethod APIs are available in Payments v1.3.0+)

## Installation and upgrade

```bash
composer require itmosoft/laravel-subscriptions
composer update itmosoft/laravel-payments
php artisan vendor:publish --tag=subscriptions-config
php artisan vendor:publish --tag=subscriptions-migrations
php artisan migrate
```

The existing Composer constraint `^1.2` accepts Payments `1.3.0`; no dependency-constraint change is required for Phase 6A.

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

## Payment-confirmed recurring billing

Bind an implementation of `SubscriptionPaymentCollector` that collects through the selected provider and records the result through `itmosoft/laravel-payments`. A subscription period advances only after a confirmed successful collection with matching amount, currency, and local payment-ledger reference.

Use deterministic idempotency keys per subscription billing period. Reuse the same attempt and key when recovering an uncertain provider request; use a fresh key for a definitive retry after its retry time.

## Stripe PaymentIntent webhook reconciliation

`StripeSubscriptionWebhookHandler` verifies Stripe signatures using the Payments package verifier and reconciles PaymentIntent events against subscription billing attempts. It uses the existing webhook inbox for duplicate detection and validates subscription metadata, amount, currency, customer, payment method, and local payment-ledger references.

## Stripe SetupIntents and saved payment methods

Subscriptions v1.4.0 adds subscription-level saved-card management and uses the Stripe APIs introduced in `itmosoft/laravel-payments` v1.3.0.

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

A saved payment method is persisted only after the verified webhook matches the pending SetupIntent and server-side retrieval confirms the PaymentMethod ID, card type, and Stripe customer ownership. Duplicate events are recognized through the existing subscription billing webhook inbox.

### List, remove, and cancel

```php
$methods = app(StripeSubscriptionPaymentMethodManager::class);

$savedMethods = $methods->listSavedPaymentMethods($subscription);

$removed = $methods->removeSavedPaymentMethod(
    $subscription,
    $subscription->provider_payment_method_reference,
);

$cancelled = $methods->cancelPendingSetup($subscription);
```

Removal is limited to the currently saved method on that subscription and includes server-side customer ownership verification. Canceling a pending setup does not clear or replace the currently saved method.

### Security

- Authenticate the customer and authorize access to the subscription before invoking these methods.
- Never trust browser-supplied Stripe customer or PaymentMethod IDs as proof of ownership.
- A browser redirect or client callback is not proof that a card has been saved; the verified SetupIntent webhook is authoritative.
- Keep Stripe secret keys and webhook signing secrets server-side.
- Do not log SetupIntent client secrets or complete payment-method payloads.
- Use HTTPS for webhook endpoints and configure the correct endpoint signing secret.

## Provider references

The package stores external provider references in `provider`, `provider_customer_reference`, `provider_subscription_reference`, and `provider_payment_method_reference`. These are identifiers, not credentials.

## Scope notes

Subscription invoices, proration, metered usage, tax calculation, dunning communications, and automatic scheduler registration are outside this package's current scope. Use the dedicated ITMOSOFT packages for those domains.

## Tests

```bash
composer validate --strict
composer dump-autoload
composer test
```

`tests/Feature/StripeSubscriptionSetupIntegrationTest.php` exercises the Phase 6B saved-card workflow using a dedicated fake gateway that explicitly implements the Phase 6A Stripe methods. The production `PaymentGateway` interface remains unchanged.

## License

MIT.
