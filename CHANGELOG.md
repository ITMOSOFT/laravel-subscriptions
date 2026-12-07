# Changelog

All notable changes to `itmosoft/laravel-subscriptions` are documented here.

## [1.4.1] - Unreleased

### Added
- Dedicated Stripe SetupIntent and saved-payment-method integration tests.
- Coverage for persisted customer sourcing, invalid provider/customer guards, successful and failed SetupIntent webhooks, server-side PaymentMethod ownership, duplicate webhook handling, saved-method listing/removal, and pending setup cancellation.
- A test-only Stripe gateway fake that exposes the Phase 6A methods without changing the stable `PaymentGateway` interface.

### Fixed
- Integration tests now use a fake with the same Stripe-specific method surface as the concrete Stripe gateway instead of mocking only the narrower `PaymentGateway` interface.
- Removed Mockery from the new integration suite to avoid mock cleanup and test-handler leakage.

### Compatibility
- Requires `itmosoft/laravel-payments` v1.3.0 or later for Stripe SetupIntent and PaymentMethod features.
- The existing `^1.2` Composer constraint accepts Payments v1.3.0.

## [1.4.0] - 2026-12-07

### Added
- Stripe SetupIntent creation for subscription customers.
- Off-session card setup using `usage=off_session`.
- Pending SetupIntent tracking in subscription metadata.
- Cancellation of pending SetupIntents.
- Listing of Stripe card PaymentMethods attached to the subscription customer.
- Removal of the currently saved PaymentMethod after server-side customer ownership verification.
- Verified handling of `setup_intent.succeeded` and `setup_intent.setup_failed`.
- Server-side PaymentMethod retrieval before saving the payment-method reference.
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
- Requires a compatible `itmosoft/laravel-payments` implementation containing the Phase 6A SetupIntent and PaymentMethod APIs for saved-card functionality.
- No new database migration is required for Phase 6B.

### Validation
- Existing package suite: 25 tests passed, 65 assertions.
- Dedicated Phase 6B scenarios are added in the unreleased 1.4.1 test work.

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
- Existing ledger records are reused when recovering uncertain payment outcomes.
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
