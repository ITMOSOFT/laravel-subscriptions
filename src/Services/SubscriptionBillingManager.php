<?php

namespace ItmoSoft\Subscriptions\Services;

use Illuminate\Support\Facades\DB;
use ItmoSoft\Subscriptions\Contracts\SubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\DTO\BillingResult;
use ItmoSoft\Subscriptions\Exceptions\InvalidSubscriptionTransition;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingWebhookEvent;
use Throwable;
use InvalidArgumentException;

class SubscriptionBillingManager
{
    public function __construct(private readonly SubscriptionManager $subscriptions)
    {
    }

    /** Create or retrieve one idempotent attempt for a due subscription period. */
    public function createAttempt(Subscription $subscription, string $idempotencyKey, array $metadata = []): SubscriptionBillingAttempt
    {
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('A non-empty idempotency key of at most 128 characters is required.');
        }

        return DB::transaction(function () use ($subscription, $idempotencyKey, $metadata): SubscriptionBillingAttempt {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());

            if (! in_array($locked->status, ['active', 'trialing'], true)) {
                throw new InvalidSubscriptionTransition('Only active or trialing subscriptions can be billed.');
            }
            if ($locked->next_billing_at === null || $locked->next_billing_at->isFuture()) {
                throw new InvalidSubscriptionTransition('The subscription is not due for billing.');
            }
            if ((int) $locked->amount <= 0) {
                throw new InvalidSubscriptionTransition('A zero-value subscription does not require a payment attempt.');
            }

            $periodKey = $locked->next_billing_at->format('Y-m-d\TH:i:s.uP');
            $existing = SubscriptionBillingAttempt::query()
                ->where('subscription_id', $locked->getKey())
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if ($existing->billing_period_key !== $periodKey
                    || (int) $existing->amount_minor !== (int) $locked->amount
                    || strtoupper($existing->currency) !== strtoupper($locked->currency)) {
                    throw new InvalidSubscriptionTransition('The idempotency key is already associated with a different billing amount or currency.');
                }
                return $existing;
            }

            $periodAttemptsExist = SubscriptionBillingAttempt::query()
                ->where('subscription_id', $locked->getKey())
                ->where('billing_period_key', $periodKey)
                ->exists();
            if ($periodAttemptsExist) {
                throw new InvalidSubscriptionTransition('A billing attempt already exists for this period. Use createRetryAttempt() after its retry time, or reuse its idempotency key for an uncertain request.');
            }

            return SubscriptionBillingAttempt::query()->create([
                'subscription_id' => $locked->getKey(),
                'billing_period_key' => $periodKey,
                'idempotency_key' => $idempotencyKey,
                'amount_minor' => (int) $locked->amount,
                'currency' => strtoupper($locked->currency),
                'status' => 'pending',
                'attempt_count' => 0,
                'metadata' => $metadata,
            ]);
        });
    }

    /** Create a fresh provider idempotency key for a definitive failed collection retry. */
    public function createRetryAttempt(SubscriptionBillingAttempt $failedAttempt, string $newIdempotencyKey): SubscriptionBillingAttempt
    {
        if (trim($newIdempotencyKey) === '' || strlen($newIdempotencyKey) > 128) {
            throw new InvalidArgumentException('A non-empty idempotency key of at most 128 characters is required.');
        }

        return DB::transaction(function () use ($failedAttempt, $newIdempotencyKey): SubscriptionBillingAttempt {
            $snapshot = SubscriptionBillingAttempt::query()->findOrFail($failedAttempt->getKey());
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($snapshot->subscription_id);
            $failed = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($failedAttempt->getKey());
            if ($failed->status !== 'failed' || $failed->next_retry_at === null || $failed->next_retry_at->isFuture()) {
                throw new InvalidSubscriptionTransition('Only a failed attempt whose retry time has arrived can be retried.');
            }
            if (! in_array($subscription->status, ['active', 'trialing'], true)
                || $subscription->next_billing_at === null
                || $subscription->next_billing_at->isFuture()
                || $subscription->next_billing_at->format('Y-m-d\TH:i:s.uP') !== $failed->billing_period_key) {
                throw new InvalidSubscriptionTransition('The subscription is no longer eligible for this billing-period retry.');
            }

            $existing = SubscriptionBillingAttempt::query()
                ->where('subscription_id', $failed->subscription_id)
                ->where('idempotency_key', $newIdempotencyKey)
                ->first();
            if ($existing) {
                if ($existing->billing_period_key !== $failed->billing_period_key) {
                    throw new InvalidSubscriptionTransition('The retry idempotency key was already used for another billing period.');
                }
                return $existing;
            }

            $attemptsForPeriod = SubscriptionBillingAttempt::query()
                ->where('subscription_id', $failed->subscription_id)
                ->where('billing_period_key', $failed->billing_period_key)
                ->count();
            if ($attemptsForPeriod >= (int) config('subscriptions.billing.max_attempts', 5)) {
                throw new InvalidSubscriptionTransition('The maximum number of billing attempts for this period has been reached.');
            }

            return SubscriptionBillingAttempt::query()->create([
                'subscription_id' => $failed->subscription_id,
                'billing_period_key' => $failed->billing_period_key,
                'idempotency_key' => $newIdempotencyKey,
                'amount_minor' => $failed->amount_minor,
                'currency' => $failed->currency,
                'status' => 'pending',
                'attempt_count' => 0,
                'metadata' => ['retry_of_attempt_id' => $failed->getKey()],
            ]);
        });
    }

    /**
     * Execute collection through the application's provider adapter.
     * The same idempotency key is reused when retrying an uncertain provider request.
     */
    public function collect(SubscriptionBillingAttempt $attempt, array $context = []): SubscriptionBillingAttempt
    {
        $claimed = $this->claim($attempt);
        if (in_array($claimed->status, ['succeeded', 'review_required'], true)) {
            return $claimed;
        }

        $subscription = Subscription::query()->findOrFail($claimed->subscription_id);
        if (! in_array($subscription->status, ['active', 'trialing'], true)) {
            return DB::transaction(function () use ($claimed): SubscriptionBillingAttempt {
                $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($claimed->getKey());
                $locked->forceFill([
                    'status' => 'failed', 'failure_code' => 'subscription_not_billable',
                    'failure_message' => 'Subscription is no longer active or trialing.',
                    'processing_started_at' => null, 'next_retry_at' => null,
                ])->save();
                return $locked->refresh();
            });
        }
        try {
            $collector = app(SubscriptionPaymentCollector::class);
            $result = $collector->collect($subscription, $claimed, $context);
            if (! $result->successful) {
                if (in_array(strtolower($result->status), ['pending', 'processing', 'requires_action', 'unknown'], true)) {
                    return $this->recordReview(
                        $claimed,
                        $result->failureCode ?? 'payment_outcome_unconfirmed',
                        $result->message ?? 'The provider has not confirmed a final payment outcome.',
                        $result->metadata,
                    );
                }
                return $this->recordFailure($claimed, $result->failureCode, $result->message, $result->metadata);
            }

            if ($result->amountMinor !== (int) $claimed->amount_minor
                || strtoupper($result->currency) !== strtoupper($claimed->currency)) {
                return $this->recordReview(
                    $claimed,
                    'payment_mismatch',
                    'The collected payment amount or currency does not match the billing attempt.',
                    $result->metadata,
                );
            }
            if (trim((string) $result->paymentReference) === '') {
                return $this->recordReview($claimed, 'missing_payment_reference', 'A successful collection must include the local payment ledger reference.', $result->metadata);
            }

            return $this->recordSuccess($claimed, $result);
        } catch (Throwable $exception) {
            $this->recordFailure($claimed, 'collector_exception', $exception->getMessage(), [], true);
            throw $exception;
        }
    }

    public function recordWebhook(string $provider, string $eventId, string $eventType, array $payload = [], ?int $attemptId = null): SubscriptionBillingWebhookEvent
    {
        foreach ([$provider, $eventId, $eventType] as $required) {
            if (trim($required) === '') {
                throw new InvalidArgumentException('Provider, event ID and event type are required.');
            }
        }

        return SubscriptionBillingWebhookEvent::query()->firstOrCreate(
            ['provider' => $provider, 'event_id' => $eventId],
            ['billing_attempt_id' => $attemptId, 'event_type' => $eventType, 'payload' => $payload, 'processed_at' => null],
        );
    }

    public function markWebhookProcessed(SubscriptionBillingWebhookEvent $event): SubscriptionBillingWebhookEvent
    {
        return DB::transaction(function () use ($event): SubscriptionBillingWebhookEvent {
            $locked = SubscriptionBillingWebhookEvent::query()->lockForUpdate()->findOrFail($event->getKey());
            if ($locked->processed_at === null) {
                $locked->processed_at = now();
                $locked->save();
            }
            return $locked->refresh();
        });
    }


    /**
     * Claim an inbox event before performing external work.
     *
     * The lease is deliberately separate from the transaction that performs
     * the Stripe request: no database transaction is held across network I/O.
     */
    public function claimWebhookProcessing(SubscriptionBillingWebhookEvent $event, ?int $leaseMinutes = null): ?string
    {
        return DB::transaction(function () use ($event, $leaseMinutes): ?string {
            $locked = SubscriptionBillingWebhookEvent::query()->lockForUpdate()->findOrFail($event->getKey());

            if ($locked->processed_at !== null) {
                return null;
            }

            $leaseMinutes = max(1, $leaseMinutes ?? (int) config('subscriptions.webhooks.processing_lease_minutes', 5));
            if ($locked->processing_started_at !== null
                && $locked->processing_started_at->gt(now()->subMinutes($leaseMinutes))) {
                return null;
            }

            $token = bin2hex(random_bytes(32));
            $locked->forceFill([
                'processing_started_at' => now(),
                'processing_token' => $token,
                'processing_attempts' => (int) $locked->processing_attempts + 1,
            ])->save();

            return $token;
        });
    }

    /** Complete an inbox event only when the caller still owns its lease. */
    public function completeWebhookProcessing(SubscriptionBillingWebhookEvent $event, string $token): bool
    {
        return DB::transaction(function () use ($event, $token): bool {
            $locked = SubscriptionBillingWebhookEvent::query()->lockForUpdate()->findOrFail($event->getKey());

            if ($locked->processed_at !== null || ! hash_equals((string) $locked->processing_token, $token)) {
                return false;
            }

            $locked->forceFill([
                'processed_at' => now(),
                'processing_started_at' => null,
                'processing_token' => null,
            ])->save();

            return true;
        });
    }

    /** Release a failed or unmatched event so Stripe/application retry can reclaim it. */
    public function releaseWebhookProcessing(SubscriptionBillingWebhookEvent $event, string $token): bool
    {
        return DB::transaction(function () use ($event, $token): bool {
            $locked = SubscriptionBillingWebhookEvent::query()->lockForUpdate()->findOrFail($event->getKey());

            if ($locked->processed_at !== null || ! hash_equals((string) $locked->processing_token, $token)) {
                return false;
            }

            $locked->forceFill([
                'processing_started_at' => null,
                'processing_token' => null,
            ])->save();

            return true;
        });
    }

    /** Reconcile a verified provider success, including outcomes arriving after a timeout. */
    public function reconcileVerifiedWebhookSuccess(SubscriptionBillingAttempt $attempt, BillingResult $result): SubscriptionBillingAttempt
    {
        if (! $result->successful || $result->status !== 'succeeded'
            || $result->amountMinor !== (int) $attempt->amount_minor
            || strtoupper($result->currency) !== strtoupper($attempt->currency)
            || trim((string) $result->paymentReference) === '') {
            throw new InvalidArgumentException('A verified webhook success must match the attempt amount/currency and include a local payment reference.');
        }

        return DB::transaction(function () use ($attempt, $result): SubscriptionBillingAttempt {
            $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            if ($locked->status === 'succeeded') {
                return $locked;
            }
            if (! in_array($locked->status, ['pending', 'processing', 'failed', 'review_required'], true)) {
                throw new InvalidSubscriptionTransition("A verified webhook cannot reconcile an attempt in [{$locked->status}] state.");
            }

            $locked->forceFill([
                'status' => 'processing',
                'processing_started_at' => now(),
                'next_retry_at' => null,
            ])->save();

            return $this->recordSuccess($locked, $result);
        });
    }

    /** Reconcile a verified definitive provider failure. */
    public function reconcileVerifiedWebhookFailure(SubscriptionBillingAttempt $attempt, ?string $code, ?string $message, array $metadata = []): SubscriptionBillingAttempt
    {
        return DB::transaction(function () use ($attempt, $code, $message, $metadata): SubscriptionBillingAttempt {
            $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            if ($locked->status === 'succeeded') {
                return $locked;
            }
            if (! in_array($locked->status, ['pending', 'processing', 'failed', 'review_required'], true)) {
                throw new InvalidSubscriptionTransition("A verified webhook cannot fail an attempt in [{$locked->status}] state.");
            }
            $locked->forceFill(['status' => 'processing', 'processing_started_at' => now()])->save();

            return $this->recordFailure($locked, $code, $message, $metadata, false);
        });
    }

    /** Hold a verified but non-final or inconsistent provider outcome for manual review. */
    public function reconcileVerifiedWebhookReview(SubscriptionBillingAttempt $attempt, string $code, string $message, array $metadata = []): SubscriptionBillingAttempt
    {
        return DB::transaction(function () use ($attempt, $code, $message, $metadata): SubscriptionBillingAttempt {
            $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            if ($locked->status === 'succeeded') {
                return $locked;
            }
            if (! in_array($locked->status, ['pending', 'processing', 'failed', 'review_required'], true)) {
                throw new InvalidSubscriptionTransition("A verified webhook cannot review an attempt in [{$locked->status}] state.");
            }

            return $this->recordReview($locked, $code, $message, $metadata);
        });
    }

    private function claim(SubscriptionBillingAttempt $attempt): SubscriptionBillingAttempt
    {
        return DB::transaction(function () use ($attempt): SubscriptionBillingAttempt {
            $snapshot = SubscriptionBillingAttempt::query()->findOrFail($attempt->getKey());
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($snapshot->subscription_id);
            $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            if ($locked->status === 'succeeded') {
                return $locked;
            }
            if ($locked->status === 'review_required') {
                return $locked;
            }
            if (! in_array($locked->status, ['pending', 'processing', 'failed'], true)) {
                throw new InvalidSubscriptionTransition("Billing attempt in [{$locked->status}] state cannot be collected.");
            }
            if (! in_array($subscription->status, ['active', 'trialing'], true)
                || $subscription->next_billing_at === null
                || $subscription->next_billing_at->isFuture()
                || $subscription->next_billing_at->format('Y-m-d\TH:i:s.uP') !== $locked->billing_period_key) {
                throw new InvalidSubscriptionTransition('The subscription is no longer eligible for this billing-period collection.');
            }
            if ($locked->status === 'failed') {
                if (! ($locked->metadata['retry_same_key'] ?? false)) {
                    throw new InvalidSubscriptionTransition('A definitive failure requires createRetryAttempt() with a fresh idempotency key.');
                }
                if ($locked->next_retry_at && $locked->next_retry_at->isFuture()) {
                    throw new InvalidSubscriptionTransition('The billing attempt is not eligible for retry yet.');
                }
            }

            $processingLeaseExpired = $locked->status === 'processing'
                && (! $locked->processing_started_at
                    || $locked->processing_started_at->lte(
                        now()->subMinutes((int) config('subscriptions.billing.processing_lease_minutes', 10))
                    ));

            if ($locked->status === 'processing'
                && ! $processingLeaseExpired) {
                throw new InvalidSubscriptionTransition('This billing attempt is already being processed.');
            }

            $maxRecoveries = max(1, (int) config('subscriptions.billing.max_attempts', 5));
            if ($locked->attempt_count >= $maxRecoveries) {
                if ($processingLeaseExpired) {
                    $locked->forceFill([
                        'status' => 'review_required',
                        'failure_code' => 'processing_recovery_limit_reached',
                        'failure_message' => 'The processing lease expired after the maximum number of recovery attempts. The provider outcome is unknown and requires manual reconciliation.',
                        'processing_started_at' => null,
                        'next_retry_at' => null,
                        'metadata' => array_merge((array) $locked->metadata, [
                            'reconciliation_required' => true,
                            'reconciliation_reason' => 'Processing recovery limit reached while the provider outcome remained unconfirmed.',
                            'processing_recovery_exhausted_at' => now()->toISOString(),
                        ]),
                    ])->save();

                    return $locked->refresh();
                }

                throw new InvalidSubscriptionTransition('The maximum number of processing recoveries has been reached for this attempt.');
            }

            $locked->forceFill([
                'status' => 'processing',
                'attempt_count' => (int) $locked->attempt_count + 1,
                'processing_started_at' => now(),
                'next_retry_at' => null,
                'failure_code' => null,
                'failure_message' => null,
                'metadata' => array_merge((array) $locked->metadata, ['retry_same_key' => false]),
            ])->save();

            return $locked->refresh();
        });
    }

    private function recordSuccess(SubscriptionBillingAttempt $attempt, BillingResult $result): SubscriptionBillingAttempt
    {
        return DB::transaction(function () use ($attempt, $result): SubscriptionBillingAttempt {
            $snapshot = SubscriptionBillingAttempt::query()->findOrFail($attempt->getKey());
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($snapshot->subscription_id);
            $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            if ($locked->status === 'succeeded') {
                return $locked;
            }
            if ($locked->status !== 'processing') {
                throw new InvalidSubscriptionTransition('Only a processing billing attempt can succeed.');
            }

            $successMetadata = array_merge((array) $locked->metadata, $result->metadata);
            unset($successMetadata['reconciliation_required'], $successMetadata['reconciliation_reason']);
            $locked->forceFill([
                'status' => 'succeeded',
                'payment_reference' => $result->paymentReference,
                'gateway_reference' => $result->gatewayReference,
                'succeeded_at' => now(),
                'processing_started_at' => null,
                'next_retry_at' => null,
                'metadata' => $successMetadata,
            ])->save();

            if ((int) $subscription->getKey() !== (int) $locked->subscription_id) {
                throw new InvalidSubscriptionTransition('Billing attempt subscription reference changed unexpectedly.');
            }
            $periodStillCurrent = $subscription->next_billing_at !== null
                && $subscription->next_billing_at->format('Y-m-d\TH:i:s.uP') === $locked->billing_period_key;
            $anotherAttemptInFlight = SubscriptionBillingAttempt::query()
                ->where('subscription_id', $locked->subscription_id)
                ->where('billing_period_key', $locked->billing_period_key)
                ->where('id', '<>', $locked->getKey())
                ->whereIn('status', ['pending', 'processing'])
                ->exists();

            if (in_array($subscription->status, ['active', 'trialing'], true) && $periodStillCurrent && ! $anotherAttemptInFlight) {
                $this->subscriptions->renewAfterSuccessfulPayment($subscription, $locked);
            } else {
                $locked->forceFill(['metadata' => array_merge((array) $locked->metadata, [
                    'reconciliation_required' => true,
                    'reconciliation_reason' => ! $periodStillCurrent
                        ? 'The subscription billing period changed before this provider outcome was reconciled.'
                        : ($anotherAttemptInFlight
                            ? 'Another billing attempt for this period is still pending or processing; duplicate collection must be reconciled manually.'
                            : 'Subscription became non-billable while provider collection was in progress.'),
                ])])->save();
            }

            return $locked->refresh();
        });
    }

    private function recordReview(SubscriptionBillingAttempt $attempt, string $code, string $message, array $metadata = []): SubscriptionBillingAttempt
    {
        return DB::transaction(function () use ($attempt, $code, $message, $metadata): SubscriptionBillingAttempt {
            $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            $locked->forceFill([
                'status' => 'review_required',
                'failure_code' => $code,
                'failure_message' => $message,
                'processing_started_at' => null,
                'next_retry_at' => null,
                'metadata' => array_merge((array) $locked->metadata, $metadata, ['reconciliation_required' => true]),
            ])->save();
            return $locked->refresh();
        });
    }

    private function recordFailure(SubscriptionBillingAttempt $attempt, ?string $code, ?string $message, array $metadata = [], bool $retrySameKey = false): SubscriptionBillingAttempt
    {
        return DB::transaction(function () use ($attempt, $code, $message, $metadata, $retrySameKey): SubscriptionBillingAttempt {
            $locked = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            if ($locked->status === 'succeeded') {
                return $locked;
            }

            $maxAttempts = (int) config('subscriptions.billing.max_attempts', 5);
            $baseDelay = (int) config('subscriptions.billing.retry_delay_minutes', 60);
            $maxDelay = (int) config('subscriptions.billing.max_retry_delay_minutes', 10080);
            $periodAttemptCount = SubscriptionBillingAttempt::query()
                ->where('subscription_id', $locked->subscription_id)
                ->where('billing_period_key', $locked->billing_period_key)
                ->count();
            $retryAllowed = $periodAttemptCount < $maxAttempts;
            $delay = min($baseDelay * (2 ** max(0, $periodAttemptCount - 1)), $maxDelay);

            $locked->forceFill([
                'status' => 'failed',
                'failure_code' => $code,
                'failure_message' => $message,
                'processing_started_at' => null,
                'next_retry_at' => $retryAllowed ? now()->addMinutes($delay) : null,
                'metadata' => array_merge((array) $locked->metadata, $metadata, ['retry_same_key' => $retrySameKey]),
            ])->save();

            return $locked->refresh();
        });
    }
}
