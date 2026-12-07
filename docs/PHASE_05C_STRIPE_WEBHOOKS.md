# Phase 5C — Stripe subscription webhook reconciliation

## Responsibility split

- `laravel-payments` owns Stripe signature verification. This phase reuses its existing `StripeWebhookSignatureVerifier`; no second verifier or payment webhook schema is introduced.
- `laravel-subscriptions` owns subscription billing event correlation, billing-attempt reconciliation and subscription-period advancement.
- The Payments ledger is updated only through `PaymentManager` APIs. Subscription code does not write directly to Payments tables.

## Supported events

- `payment_intent.succeeded`: validates the PaymentIntent ID, `amount_received`, currency, subscription metadata, billing attempt and linked local payment; captures the local pending/authorized ledger entry if required; marks the attempt successful and advances the subscription only when the billing period is still current and no sibling attempt remains in flight.
- `payment_intent.payment_failed`: validates the intent amount/currency, marks a pending/authorized local payment failed and records a definitive billing failure with the configured retry timing.
- `payment_intent.processing` and `payment_intent.requires_action`: hold the attempt for manual reconciliation. They do not mark a payment successful or advance the period.
- Other event types are recorded and marked ignored.

The handler expects Stripe PaymentIntent metadata set by the recurring collector:

- `subscription_id`
- `billing_attempt_id`

Events with subscription metadata but no matching attempt are retained in the subscription webhook inbox as unprocessed (`unmatched`) for manual correlation. Non-subscription PaymentIntent events are marked ignored.

## Register an application endpoint

The package deliberately does not register a public route automatically. Add a route in the consuming application:

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionWebhookHandler;

Route::post('/webhooks/stripe/subscriptions', function (
    Request $request,
    StripeSubscriptionWebhookHandler $handler,
) {
    $result = $handler->handle(
        $request->getContent(),
        (string) $request->header('Stripe-Signature'),
    );

    return response()->json([
        'status' => $result->status,
        'event_id' => $result->eventId,
        'event_type' => $result->eventType,
        'billing_attempt_id' => $result->billingAttemptId,
        'message' => $result->message,
    ], $result->status === 'unmatched' ? 202 : 200);
})->name('webhooks.stripe.subscriptions');
```

For Laravel applications using the newer middleware configuration, exclude the endpoint from CSRF verification using the application's supported `validateCsrfTokens(except: [...])` configuration. Do not disable CSRF globally.

Configure `STRIPE_WEBHOOK_SECRET` for this endpoint. The handler reads it from `itmosoft-payments.gateways.stripe.webhook_secret`. The secret must be the endpoint-specific signing secret from Stripe, not the API secret key.

Subscribe the endpoint to the four supported PaymentIntent event types above. Stripe retries non-2xx responses; the handler returns `202` for unmatched events after retaining them for manual reconciliation.

## Processing guarantees and safety

- Signature verification runs against the exact raw body before JSON parsing or inbox insertion.
- Timestamp tolerance comes from the existing Payments configuration (`STRIPE_WEBHOOK_TOLERANCE`, 300 seconds by default).
- `(provider, event_id)` uniqueness plus row locking makes repeated/concurrent deliveries idempotent.
- The inbox stores a minimal allowlisted payload; it intentionally excludes `client_secret`, payment method details and billing details.
- Success requires exact integer minor-unit amount and currency matching.
- The PaymentIntent customer and payment-method references must match the subscription's saved Stripe references.
- The local ledger row must be linked through `payments_ledger_id` in billing-attempt metadata and must itself identify the same billing attempt.
- The handler never creates a replacement ledger payment when the link is missing. It places the attempt in `review_required` instead.
- A captured ledger row must already identify the same PaymentIntent. Conflicting references are not overwritten.
- A late success for an older attempt does not advance a changed billing period. If another attempt for the same period is pending/processing, the successful charge is recorded but period advancement is flagged for manual reconciliation to avoid a second charge.
- Webhook events do not change subscription state based only on redirects or client-side status.

## Installation and verification

After applying the patch, update the package dependencies and lock file:

```bash
composer update itmosoft/laravel-money itmosoft/laravel-payments --with-all-dependencies
composer validate --strict
composer dump-autoload
composer test
php artisan migrate
```

No new migration is required. The existing subscription billing webhook inbox already supports nullable `billing_attempt_id`, event deduplication and processed timestamps.

## Operational note

Monitor `itmosoft_subscription_billing_webhook_events` for rows with `processed_at IS NULL` and `billing_attempt_id IS NULL`; these are unmatched events requiring investigation. Monitor billing attempts in `review_required` and resolve them through a deliberate application-level reconciliation workflow before any further collection attempt.
