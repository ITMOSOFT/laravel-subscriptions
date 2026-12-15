<?php

namespace ItmoSoft\Subscriptions\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ItmoSoft\Subscriptions\Contracts\SubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\DTO\BillingResult;
use ItmoSoft\Subscriptions\Exceptions\InvalidSubscriptionTransition;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;
use ItmoSoft\Subscriptions\Models\SubscriptionPlan;
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;
use ItmoSoft\Subscriptions\Services\SubscriptionManager;
use ItmoSoft\Subscriptions\Tests\TestCase;

class SubscriptionBillingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        $this->artisan('migrate', ['--database' => 'testing']);
    }

    private function dueSubscription(): Subscription
    {
        $userClass = new class extends Model {
            protected $table = 'users';
            protected $guarded = [];
        };
        $user = $userClass->newQuery()->create(['name' => 'Billing Test']);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Monthly', 'slug' => 'monthly-billing', 'amount' => 1999,
            'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1, 'is_active' => true,
        ]);
        $subscription = app(SubscriptionManager::class)->start($user, $plan);
        $subscription->forceFill(['next_billing_at' => now()->subMinute(), 'current_period_ends_at' => now()->subMinute()])->save();
        return $subscription->refresh();
    }

    public function test_successful_collection_advances_period_once(): void
    {
        $subscription = $this->dueSubscription();
        $before = $subscription->current_period_ends_at->timestamp;
        app()->bind(SubscriptionPaymentCollector::class, fn () => new class implements SubscriptionPaymentCollector {
            public function collect(Subscription $subscription, SubscriptionBillingAttempt $attempt, array $context = []): BillingResult
            {
                return new BillingResult(true, 'succeeded', $attempt->amount_minor, $attempt->currency, 'payments:42', 'gw_42');
            }
        });
        $billing = app(SubscriptionBillingManager::class);
        $attempt = $billing->createAttempt($subscription, 'renewal-'.$subscription->id.'-period-2');
        $completed = $billing->collect($attempt);
        $newEnd = $subscription->fresh()->current_period_ends_at->timestamp;

        $this->assertSame('succeeded', $completed->status);
        $this->assertSame('payments:42', $completed->payment_reference);
        $this->assertGreaterThan($before, $newEnd);
        $this->assertNotNull($completed->subscription_period_advanced_at);

        $billing->collect($completed);
        $this->assertSame($newEnd, $subscription->fresh()->current_period_ends_at->timestamp);
    }

    public function test_failed_collection_does_not_advance_subscription(): void
    {
        $subscription = $this->dueSubscription();
        $before = $subscription->current_period_ends_at->timestamp;
        app()->bind(SubscriptionPaymentCollector::class, fn () => new class implements SubscriptionPaymentCollector {
            public function collect(Subscription $subscription, SubscriptionBillingAttempt $attempt, array $context = []): BillingResult
            {
                return new BillingResult(false, 'declined', $attempt->amount_minor, $attempt->currency, failureCode: 'card_declined');
            }
        });
        $billing = app(SubscriptionBillingManager::class);
        $attempt = $billing->createAttempt($subscription, 'failed-renewal-'.$subscription->id);
        $failed = $billing->collect($attempt);

        $this->assertSame('failed', $failed->status);
        $this->assertSame('card_declined', $failed->failure_code);
        $this->assertNotNull($failed->next_retry_at);
        $this->assertSame($before, $subscription->fresh()->current_period_ends_at->timestamp);
    }

    public function test_amount_mismatch_is_not_accepted_as_success(): void
    {
        $subscription = $this->dueSubscription();
        app()->bind(SubscriptionPaymentCollector::class, fn () => new class implements SubscriptionPaymentCollector {
            public function collect(Subscription $subscription, SubscriptionBillingAttempt $attempt, array $context = []): BillingResult
            {
                return new BillingResult(true, 'succeeded', $attempt->amount_minor - 1, $attempt->currency, 'payments:43');
            }
        });
        $billing = app(SubscriptionBillingManager::class);
        $attempt = $billing->createAttempt($subscription, 'mismatch-'.$subscription->id);
        $failed = $billing->collect($attempt);

        $this->assertSame('review_required', $failed->status);
        $this->assertSame('payment_mismatch', $failed->failure_code);
        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_idempotency_key_returns_same_attempt(): void
    {
        $subscription = $this->dueSubscription();
        $billing = app(SubscriptionBillingManager::class);
        $first = $billing->createAttempt($subscription, 'same-key');
        $second = $billing->createAttempt($subscription, 'same-key');
        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('itmosoft_subscription_billing_attempts', 1);
    }

    public function test_definitive_failure_can_create_new_idempotency_attempt_after_retry_time(): void
    {
        $subscription = $this->dueSubscription();
        app()->bind(SubscriptionPaymentCollector::class, fn () => new class implements SubscriptionPaymentCollector {
            public function collect(Subscription $subscription, SubscriptionBillingAttempt $attempt, array $context = []): BillingResult
            {
                return new BillingResult(false, 'declined', $attempt->amount_minor, $attempt->currency, failureCode: 'card_declined');
            }
        });
        $billing = app(SubscriptionBillingManager::class);
        $first = $billing->createAttempt($subscription, 'first-key');
        $failed = $billing->collect($first);
        $failed->forceFill(['next_retry_at' => now()->subMinute()])->save();

        $retry = $billing->createRetryAttempt($failed, 'second-key');
        $this->assertNotSame($first->id, $retry->id);
        $this->assertSame($first->billing_period_key, $retry->billing_period_key);
        $this->assertSame('second-key', $retry->idempotency_key);
    }

    public function test_direct_renewal_is_blocked(): void
    {
        $subscription = $this->dueSubscription();
        $this->expectException(InvalidSubscriptionTransition::class);
        app(SubscriptionManager::class)->renew($subscription);
    }

    public function test_webhook_events_are_idempotent(): void
    {
        $billing = app(SubscriptionBillingManager::class);
        $first = $billing->recordWebhook('stripe', 'evt_123', 'invoice.payment_succeeded', ['id' => 'evt_123']);
        $second = $billing->recordWebhook('stripe', 'evt_123', 'invoice.payment_succeeded', ['id' => 'evt_123']);
        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('itmosoft_subscription_billing_webhook_events', 1);
    }

    public function test_active_processing_lease_rejects_a_second_worker(): void
    {
        $subscription = $this->dueSubscription();
        $attempt = app(SubscriptionBillingManager::class)->createAttempt($subscription, 'active-lease-key');
        $attempt->forceFill([
            'status' => 'processing',
            'attempt_count' => 1,
            'processing_started_at' => now()->subMinutes(2),
        ])->save();

        $this->expectException(InvalidSubscriptionTransition::class);
        app(SubscriptionBillingManager::class)->collect($attempt->fresh());
    }

    public function test_expired_processing_lease_is_reclaimed_using_the_existing_attempt(): void
    {
        $subscription = $this->dueSubscription();
        $attempt = app(SubscriptionBillingManager::class)->createAttempt($subscription, 'stale-lease-key');
        $attempt->forceFill([
            'status' => 'processing',
            'attempt_count' => 1,
            'processing_started_at' => now()->subMinutes(20),
            'metadata' => ['payments_ledger_id' => 77],
        ])->save();

        $collectedAttemptId = null;
        app()->bind(SubscriptionPaymentCollector::class, function () use (&$collectedAttemptId) {
            return new class($collectedAttemptId) implements SubscriptionPaymentCollector {
                public function __construct(private mixed &$capturedAttemptId) {}
                public function collect(Subscription $subscription, SubscriptionBillingAttempt $attempt, array $context = []): BillingResult
                {
                    $this->capturedAttemptId = $attempt->getKey();
                    return new BillingResult(false, 'requires_action', $attempt->amount_minor, $attempt->currency,
                        failureCode: 'outcome_unconfirmed', message: 'Provider outcome remains unconfirmed.');
                }
            };
        });

        $result = app(SubscriptionBillingManager::class)->collect($attempt->fresh());

        $this->assertSame($attempt->getKey(), $collectedAttemptId);
        $this->assertSame('review_required', $result->status);
        $this->assertSame(2, $result->attempt_count);
        $this->assertSame(77, $result->metadata['payments_ledger_id']);
    }

    public function test_exhausted_expired_processing_lease_moves_to_review_without_calling_provider(): void
    {
        config()->set('subscriptions.billing.max_attempts', 2);
        $subscription = $this->dueSubscription();
        $attempt = app(SubscriptionBillingManager::class)->createAttempt($subscription, 'exhausted-lease-key');
        $attempt->forceFill([
            'status' => 'processing',
            'attempt_count' => 2,
            'processing_started_at' => now()->subMinutes(20),
            'metadata' => ['payments_ledger_id' => 88, 'retry_same_key' => true],
        ])->save();

        $collectorCalled = false;
        app()->bind(SubscriptionPaymentCollector::class, function () use (&$collectorCalled) {
            return new class($collectorCalled) implements SubscriptionPaymentCollector {
                public function __construct(private mixed &$called) {}
                public function collect(Subscription $subscription, SubscriptionBillingAttempt $attempt, array $context = []): BillingResult
                {
                    $this->called = true;
                    return new BillingResult(true, 'succeeded', $attempt->amount_minor, $attempt->currency, 'payments:unexpected');
                }
            };
        });

        $result = app(SubscriptionBillingManager::class)->collect($attempt->fresh());

        $this->assertFalse($collectorCalled);
        $this->assertSame('review_required', $result->status);
        $this->assertSame('processing_recovery_limit_reached', $result->failure_code);
        $this->assertNull($result->processing_started_at);
        $this->assertNull($result->next_retry_at);
        $this->assertTrue($result->metadata['reconciliation_required']);
        $this->assertArrayHasKey('processing_recovery_exhausted_at', $result->metadata);
        $this->assertSame(88, $result->metadata['payments_ledger_id']);
    }
}
