# Changelog

All notable changes to `itmosoft/laravel-subscriptions` are documented here.

## [Unreleased]

### Added
- Durable processing leases for SetupIntent webhook inbox events.
- Expired lease recovery and token ownership checks for event completion/release.
- Atomic commit of the verified saved PaymentMethod update and webhook completion.

### Fixed
- Prevent concurrent SetupIntent webhook workers from performing duplicate PaymentMethod retrievals.
- Release the processing lease after retryable exceptions so the same event can be safely retried.
- Preserve Stripe API calls outside database transactions.

### Tests
- Cover active lease exclusion, stale lease reclaim, stale-owner rejection, and retryable lease release.

### Fixed
- Complete `setup_intent.setup_failed` inbox processing in the same database transaction as clearing the matching pending SetupIntent, preventing a crash window that could leave an unprocessed but no-longer-matching event.
- Document that an active SetupIntent processing lease must map to HTTP 503 so Stripe retries instead of acknowledging the event prematurely.

### Tests
- Verify webhook completion rolls back when the enclosing setup transaction fails.


### Fixed
- Move an expired `processing` billing attempt to `review_required` when its configured processing-recovery limit has been exhausted.
- Preserve the existing attempt idempotency key and Payments ledger reference during stale-lease recovery.
- Prevent the payment collector from being invoked again after an exhausted recovery lease, because the provider outcome may be unknown.

### Tests
- Cover rejection of a second worker while a processing lease is active.
- Cover recovery of an expired processing lease using the existing billing attempt.
- Cover exhausted lease recovery moving to manual reconciliation without another provider call.

## [1.4.2] - 2026-12-15

### Fixed
- Corrected the fake PaymentIntent identifier in the Stripe webhook integration test to conform to the existing handler's `pi_` plus alphanumeric ID validation. No production code change.

### Added
- Dedicated Stripe SetupIntent and saved-payment-method integration tests.
- Coverage for persisted customer sourcing, invalid provider/customer guards, successful and failed SetupIntent webhooks, server-side PaymentMethod ownership, duplicate webhook handling, saved-method listing/removal, and pending setup cancellation.
- A test-only Stripe gateway fake that exposes the Phase 6A methods without changing the stable `PaymentGateway` interface.
- End-to-end Stripe recurring billing integration tests using the real Stripe gateway adapter, local Payments ledger, and subscription webhook handler.
- Coverage for successful collection, idempotent recovery after retryable Stripe server errors, definitive HTTP 402 declines, and webhook reconciliation after a non-final PaymentIntent response.

### Fixed
- Integration tests use a dedicated fake with the Stripe-specific Phase 6A method surface rather than mocking only the narrower `PaymentGateway` interface.
- Stripe HTTP 402 payment declines are recorded as definitive failures and require a fresh idempotency key for a later retry.
- Retryable Stripe connection, rate-limit, and server errors continue to reuse the original billing attempt and provider idempotency key.
- Payment ledger creation and billing-attempt ledger-reference persistence now occur in one transaction under a billing-attempt row lock, preventing duplicate local ledger rows from concurrent or stale workers.
- Replaced the collector's mock-only success test with guard tests; the new feature suite exercises the real gateway, ledger, and webhook flow.

### Compatibility
- Requires `itmosoft/laravel-payments:^1.3` for Stripe SetupIntent, PaymentMethod, and gateway exception APIs.
- No new database migration.
- No breaking change to the `PaymentGateway` or `SubscriptionPaymentCollector` contracts.

## [1.4.1] - 2026-12-07

### Fixed
- Corrected subscription billing integration test fixtures and Stripe webhook fake identifiers.

## [1.4.0] - 2026-12-07

### Added
- Stripe SetupIntent creation for subscription customers.
- Off-session card setup using `usage=off_session`.
- Pending SetupIntent tracking in subscription metadata.
- Cancellation of pending SetupIntents.
- Listing of Stripe card PaymentMethods attached to the subscription customer.
- Removal of the currently saved PaymentMethod after server-side customer ownership verification.
- Verified handling of `setup_intent.succeeded` and `setup_intent.setup_failed`.
- Duplicate event protection through the existing subscription billing webhook inbox.
- `StripeSetupResult` DTO for SetupIntent creation results.

### Security
- Derive the Stripe customer reference from the persisted subscription rather than browser input.
- Persist a saved PaymentMethod only after a valid Stripe webhook, pending SetupIntent correlation, and server-side ownership/type checks.
- Restrict detach operations to the payment method currently saved on the subscription.
- Keep Stripe API requests outside database transactions; lock and recheck local subscription state before persisting.

### Compatibility
- PHP 8.3+
- Laravel 12 and 13.
- Requires a compatible `itmosoft/laravel-payments` implementation containing the Phase 6A SetupIntent and PaymentMethod APIs.
- No new database migration is required for Phase 6B.

## [1.3.0] - 2026-12-07

### Added
- Stripe PaymentIntent webhook reconciliation.
- Stripe webhook signature verification using the Payments package verifier.
- Successful and failed recurring payment reconciliation.
- Payment ledger capture through `laravel-payments`.
- Subscription billing-attempt correlation using Stripe metadata.
- Duplicate webhook event protection.
- Manual reconciliation handling for unmatched events and conflicting payment states.
- Protection against incorrect subscription period advancement.

### Improved
- Reuse the existing subscription billing webhook inbox.
- Validate Stripe customer, payment method, amount, currency, and PaymentIntent references.
- Preserve package boundaries between Payments and Subscriptions.

## [1.2.0] - 2026-12-07

### Added
- Stripe PaymentIntent webhook reconciliation foundation.
- Stripe webhook event deduplication.
- Successful and failed subscription payment reconciliation.
- Handling for processing and action-required payments.
- Unmatched webhook event handling.
- Protection against concurrent billing attempts.
- Subscription billing period reconciliation.

## [1.1.0] - 2026-12-03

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
- Existing ledger records are reused when recovering uncertain provider outcomes.
- Direct renewal without a successful billing attempt is blocked.

### Compatibility
- Require `itmosoft/laravel-money:^1.0.2`.
- Require `itmosoft/laravel-payments:^1.2`.
- PHP 8.3+
- Laravel 12 and Laravel 13.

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
