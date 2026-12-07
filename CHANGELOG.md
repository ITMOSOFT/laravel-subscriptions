# Changelog

## Unreleased — Phase 5C Stripe webhook reconciliation

- Added a Stripe subscription webhook handler that reuses the Payments package's timestamped signature verifier.
- Added idempotent handling for PaymentIntent succeeded, payment_failed, processing and requires_action events.
- Correlate webhook events using Stripe `subscription_id` and `billing_attempt_id` metadata.
- Reconcile local payment ledger entries only through the Payments `PaymentManager` API.
- Validate captured amount, currency, PaymentIntent reference and local ledger linkage before marking an attempt successful.
- Retain unmatched events for manual correlation and store only an allowlisted webhook payload.
- Prevent late or competing billing attempts from advancing a changed subscription period automatically.
- Added feature tests for successful reconciliation, duplicate delivery, failures, amount mismatch and invalid signatures.

All notable changes to `itmosoft/laravel-subscriptions` are documented in this file.

## [1.2.0] - 2026-12-07

### Added
- Stripe PaymentIntent webhook reconciliation.
- Stripe webhook event deduplication.
- Successful and failed subscription payment reconciliation.
- Handling for processing and action-required payments.
- Unmatched webhook event handling.
- Protection against concurrent billing attempts.
- Subscription billing period reconciliation.

## [1.1.0] - Unreleased

### Added
- Provider customer, subscription and payment-method references.
- Subscription billing-attempt records with billing-period identity and idempotency keys.
- Payment-collection contract and normalized billing result DTO.
- Payment-confirmed subscription period renewal.
- Stripe off-session recurring-payment collector using PaymentIntents.
- Automatic capture for recurring Stripe payments.
- Local payment ledger integration through `laravel-payments`.
- Exact minor-to-major currency conversion through `laravel-money`.
- Idempotent provider webhook inbox.
- Configurable retry timing and stale-processing leases.

### Improved
- Subscription periods advance only after successful payment confirmation.
- Definitive failures support retries with fresh provider idempotency keys.
- Uncertain provider outcomes reuse the original idempotency key.
- Amount/currency mismatches and missing ledger references require manual review.
- Existing ledger records are reused when recovering uncertain payment outcomes.
- Direct renewal without a successful billing attempt is blocked.

### Compatibility
- Require `itmosoft/laravel-money:^1.0.2`.
- Require `itmosoft/laravel-payments:^1.2`.
- PHP 8.3+
- Laravel 12 and Laravel 13.

### Important Notes
- Applications must configure and bind a `SubscriptionPaymentCollector` implementation.
- Stripe recurring collection requires a saved Stripe customer and reusable payment method.
- Currencies with more than two fraction digits remain blocked by the current Payments ledger precision limitation.
- Provider webhook signature verification and provider-specific webhook reconciliation remain application integration responsibilities.

## [1.0.2] - 2026-11-25

### Fixed
- Validate persisted subscriber and plan models before starting subscriptions.
- Validate plan amounts, currencies, intervals and interval counts.
- Reject past or current trial end timestamps.
- Set next billing date consistently for trial and non-trial subscriptions.
- Revalidate active plan state under a database row lock.
- Ensure resume uses the locked database subscription period end.
- Reject lifecycle operations on unsaved subscriptions.
- Expand subscription lifecycle regression tests.

## [1.0.1] - 2026-11-07

### Fixed
- Retain the persisted subscriber model in the PHPUnit fixture so its primary key is available to subscription creation tests.

## [1.0.0] - 2026-11-07

### Added
- Initial subscription plans.
- Subscriber subscriptions.
- Subscription lifecycle operations.
- Subscription status history.

