# Phase 5 patch manifest

Apply this archive to the root of `ITMOSOFT/laravel-subscriptions`.

## New files

- `src/Contracts/SubscriptionPaymentCollector.php`
- `src/DTO/BillingResult.php`
- `src/Models/SubscriptionBillingAttempt.php`
- `src/Models/SubscriptionBillingWebhookEvent.php`
- `src/Services/SubscriptionBillingManager.php`
- `database/migrations/2026_12_03_000001_add_provider_references_to_subscriptions_table.php`
- `database/migrations/2026_12_03_000002_create_subscription_billing_attempts_table.php`
- `database/migrations/2026_12_03_000003_create_subscription_billing_webhook_events_table.php`
- `tests/Feature/SubscriptionBillingTest.php`
- `docs/PHASE-05-BILLING.md`
- `UPGRADE-PHASE-05.md`

## Replaced/updated files

- `src/Models/Subscription.php` — adds billing attempt relation.
- `src/Services/SubscriptionManager.php` — blocks unverified direct renewal and adds payment-confirmed renewal.
- `src/SubscriptionsServiceProvider.php` — registers billing manager and config/migrations.
- `config/subscriptions.php` — adds billing retry and processing-lease settings.
- `README.md` — documents new billing API and integration constraints.
- `CHANGELOG.md` — preserves prior release history and adds Phase 5 notes.

No Composer dependency change is required. The collector is an application/provider adapter boundary; it must call the configured gateway and record the confirmed payment through `itmosoft/laravel-payments`.
