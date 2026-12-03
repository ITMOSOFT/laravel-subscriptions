# Phase 5 — Subscription billing foundation

## Included

1. Provider reference fields on subscriptions.
2. Billing attempt records with unique per-subscription idempotency keys.
3. `SubscriptionPaymentCollector` application adapter contract.
4. `BillingResult` normalized result DTO.
5. Renewal period advancement only after a successful, amount/currency-matched collection result.
6. Retry timestamps, exponential delay and stale-processing lease.
7. Provider webhook inbox with `(provider, event_id)` deduplication.

## Ownership boundaries

- Subscriptions owns subscription lifecycle, billing attempts and provider subscription references.
- Payments owns payment records, transactions and provider payment lifecycle.
- The application collector calls the provider and records the verified payment in Payments before returning success.
- Money owns currency precision/conversion. Do not divide minor units by 100 without consulting currency precision.
- Invoices owns invoice records. This phase does not create invoices because its current public create API requires an order ID.

## Operational sequence

1. Scheduler finds subscriptions where `next_billing_at <= now()` and status is `active` or `trialing`.
2. Application derives a stable key for that subscription period.
3. `createAttempt()` creates or retrieves the attempt.
4. `collect()` claims the attempt and invokes the bound collector.
5. Collector calls provider with the same idempotency key and records the confirmed payment in Payments.
6. Collector returns `BillingResult` with matching amount, currency and local payment reference.
7. Billing manager marks the attempt succeeded and advances the period in a database transaction.
8. Failed attempts receive `next_retry_at`; the application scheduler retries the same attempt/key.

## Not included

- Concrete Stripe/PayPal recurring billing provider implementations.
- Provider webhook signature verification and provider-specific event mapping.
- Invoice generation, proration, dunning notifications, tax, metered usage or automatic queue scheduling.
- Cross-database distributed transactions. Keep the relevant packages on a shared database connection where atomic local updates are required, and use an outbox/saga if separate connections are introduced.

## Acceptance tests

- A confirmed payment advances the subscription period once.
- A declined payment does not advance the period.
- Pending/unknown provider outcomes and payment amount/currency mismatches are held for reconciliation and are not automatically retried.
- Reusing an idempotency key returns the same attempt.
- Duplicate webhook events create one inbox row.
- Direct renewal without a successful billing attempt is rejected.
