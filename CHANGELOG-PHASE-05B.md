# Phase 5B — Unreleased

- Add a Stripe off-session recurring-payment collector using PaymentIntents with automatic capture.
- Record successful recurring charges through the shared `laravel-payments` ledger before subscription period advancement.
- Reuse billing-attempt idempotency keys and local payment ledger records for uncertain provider outcomes.
- Use `laravel-money` for exact minor-to-major conversion and explicitly block currencies with more than two fraction digits until the Payments ledger supports them.
