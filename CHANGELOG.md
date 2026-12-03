# Changelog

## Unreleased — Phase 5 billing foundation

- Added provider customer, subscription and payment-method references.
- Added subscription billing-attempt records with billing-period identity and idempotency keys.
- Added a payment-collection contract and normalized billing result DTO.
- Added payment-confirmed period renewal; direct renewal without a successful billing attempt is blocked.
- Added definitive-failure retries with fresh provider idempotency keys and same-key recovery for uncertain provider outcomes.
- Added amount/currency mismatch and missing-ledger-reference review states to prevent automatic recharging.
- Added configurable retry timing and stale-processing leases.
- Added an idempotent provider webhook inbox.
- Added feature tests for successful and failed collection, amount mismatch, retry idempotency, webhook deduplication and blocked direct renewal.
- Documented integration boundaries with Payments, Money and Invoices packages.

## [1.0.2] - 2026-11-25
- Validate persisted subscriber and plan models before starting subscriptions.
- Validate plan amounts, currencies, intervals and interval counts.
- Reject past or current trial end timestamps.
- Set next billing date consistently for trial and non-trial subscriptions.
- Revalidate active plan state under a database row lock.
- Ensure resume uses the locked database subscription period end.
- Reject lifecycle operations on unsaved subscriptions.
- Expand subscription lifecycle regression tests.

## [1.0.1] - 2026-11-07
- Retain the persisted subscriber model in the PHPUnit fixture so its primary key is available to subscription creation tests.

## [1.0.0] - 2026-11-07
- Initial release: plans, subscriber subscriptions, lifecycle operations and status history.
