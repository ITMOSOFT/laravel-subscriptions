# Phase 5B — Stripe off-session recurring collection

This patch adds a concrete Stripe implementation of the `SubscriptionPaymentCollector` contract introduced in Phase 5A.

## Prerequisites

1. Apply the Payments Phase 1, Phase 2 and Phase 3 patches in order to `ITMOSOFT/laravel-payments`.
2. Apply the Subscription Phase 5A patch and its migrations.
3. Install compatible releases of `itmosoft/laravel-payments` and `itmosoft/laravel-money` in the host application.
4. Save a Stripe customer reference and an attached reusable PaymentMethod reference on the subscription before attempting off-session billing.

The Stripe PaymentIntent is confirmed with `off_session=true` and `capture_method=automatic`, using the billing attempt's stable idempotency key. A successful provider capture is then recorded through `PaymentManager`; the subscription period is advanced only after the billing manager receives the confirmed local ledger reference.

## Bind the collector

In the host application's service provider:

```php
use Illuminate\Support\ServiceProvider;
use ItmoSoft\Subscriptions\Contracts\SubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentCollector;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            SubscriptionPaymentCollector::class,
            StripeSubscriptionPaymentCollector::class,
        );
    }
}
```

The package deliberately does not globally force Stripe as the only collector. Applications can bind another provider-specific collector without replacing package internals.

## Required subscription references

Populate these Phase 5A fields from a verified Stripe SetupIntent / customer-payment-method setup flow:

- `provider` = `stripe`
- `provider_customer_reference` = `cus_...`
- `provider_payment_method_reference` = `pm_...`

Do not accept these identifiers directly from an untrusted browser request. Confirm the PaymentMethod is attached to the expected customer and is suitable for off-session use before saving it.

## Amount precision boundary

Subscription `amount` / billing-attempt `amount_minor` is interpreted as minor units. The shared `laravel-money` package is used to convert it exactly to the major-unit string required by the current Payments ledger. The current Payments ledger stores major-unit values to two decimal places; this collector therefore rejects currencies configured with more than two fraction digits instead of silently rounding them. Zero- and two-decimal currencies are supported. A separate Payments ledger precision migration is required before three-decimal currencies can be enabled end-to-end.

## Failure and recovery behavior

- Stripe `succeeded`: record a captured payment in `laravel-payments`, then return success to Phase 5A.
- `requires_action`, `processing`, or other non-final outcomes: return an unconfirmed result; Phase 5A moves the attempt to `review_required` and does not advance the period.
- Definitive declined/failed result: mark the local payment failed and return a definitive failure; Phase 5A retry uses a fresh idempotency key and a new ledger payment.
- Network/uncertain exception: the existing Phase 5A manager retains the same provider idempotency key. The collector persists the local ledger payment ID on the attempt and reuses that same pending ledger record on retry.
- If the ledger already shows the payment as captured after an interrupted response, the collector recovers success from the ledger without charging again.

This phase does not yet process Stripe webhook events or implement customer portal / SetupIntent creation. Webhook reconciliation is a separate next phase; synchronous provider confirmation remains the authority for period advancement here.

## Validation

Run in both package repositories:

```bash
composer validate --strict
composer dump-autoload
composer test
```

No GitHub commit, push, tag, or release is performed by this patch workflow.
