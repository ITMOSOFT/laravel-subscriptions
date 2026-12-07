<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ItmoSoft\Money\Services\CurrencyPrecisionRegistry;
use ItmoSoft\Money\Services\MoneyManager;
use ItmoSoft\Payments\Models\Payment;
use ItmoSoft\Payments\Services\PaymentManager;
use ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;
use ItmoSoft\Subscriptions\Models\SubscriptionPlan;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionWebhookHandler;
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;
use ItmoSoft\Subscriptions\Services\SubscriptionManager;
use ItmoSoft\Subscriptions\Tests\TestCase;
use InvalidArgumentException;

final class StripeSubscriptionWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
	config()->set(
    	'itmosoft-payments.gateways.stripe.webhook_secret',
    	'whsec_test_secret'
	);
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        $this->artisan('migrate', ['--database' => 'testing']);
    }

    public function test_verified_success_webhook_captures_ledger_and_advances_subscription_once(): void
    {
        [$subscription, $attempt, $payment] = $this->attemptWithLedger();
        $before = $subscription->fresh()->current_period_ends_at->timestamp;
        $body = $this->eventBody('evt_success_1', 'payment_intent.succeeded', $subscription, $attempt, [
            'id' => 'pi_recurring1', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => 1999, 'amount_received' => 1999, 'currency' => 'usd',
        ]);

        $result = $this->handler()->handle($body, $this->signature($body));

        self::assertSame('succeeded', $result->status, $result->message);
        self::assertSame('captured', $payment->fresh()->status);
        self::assertSame('pi_recurring1', $payment->fresh()->gateway_reference);
        self::assertSame('succeeded', $attempt->fresh()->status);
        self::assertNotNull($attempt->fresh()->subscription_period_advanced_at);
        self::assertGreaterThan($before, $subscription->fresh()->current_period_ends_at->timestamp);

        $newEnd = $subscription->fresh()->current_period_ends_at->timestamp;
        $duplicate = $this->handler()->handle($body, $this->signature($body));
        self::assertSame('duplicate', $duplicate->status);
        self::assertSame($newEnd, $subscription->fresh()->current_period_ends_at->timestamp);
        self::assertDatabaseCount('itmosoft_subscription_billing_webhook_events', 1);
    }

    public function test_verified_failure_webhook_fails_payment_and_billing_attempt(): void
    {
        [$subscription, $attempt, $payment] = $this->attemptWithLedger();
        $body = $this->eventBody('evt_failed_1', 'payment_intent.payment_failed', $subscription, $attempt, [
            'id' => 'pi_recurring2', 'object' => 'payment_intent', 'status' => 'requires_payment_method',
            'amount' => 1999, 'amount_received' => 0, 'currency' => 'usd',
            'last_payment_error' => ['code' => 'card_declined', 'message' => 'Declined'],
        ]);

        $result = $this->handler()->handle($body, $this->signature($body));

        self::assertSame('failed', $result->status, $result->message);
        self::assertSame('failed', $payment->fresh()->status);
        self::assertSame('failed', $attempt->fresh()->status);
        self::assertNotNull($attempt->fresh()->next_retry_at);
        self::assertSame('active', $subscription->fresh()->status);
    }

    public function test_late_success_after_a_failure_is_held_for_manual_reconciliation(): void
    {
        [$subscription, $attempt, $payment] = $this->attemptWithLedger();
        $failedBody = $this->eventBody('evt_late_failed', 'payment_intent.payment_failed', $subscription, $attempt, [
            'id' => 'pi_late1', 'object' => 'payment_intent', 'status' => 'requires_payment_method',
            'amount' => 1999, 'amount_received' => 0, 'currency' => 'usd',
            'last_payment_error' => ['code' => 'card_declined'],
        ]);
        $failedResult = $this->handler()->handle(
    $failedBody,
    $this->signature($failedBody)
);

self::assertSame('failed', $failedResult->status, $failedResult->message);

        $successBody = $this->eventBody('evt_late_success', 'payment_intent.succeeded', $subscription, $attempt, [
            'id' => 'pi_late1', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => 1999, 'amount_received' => 1999, 'currency' => 'usd',
        ]);
        $result = $this->handler()->handle($successBody, $this->signature($successBody));

        self::assertSame('review_required', $result->status);
        self::assertSame('review_required', $attempt->fresh()->status);
        self::assertSame('failed', $payment->fresh()->status);
        self::assertNull($attempt->fresh()->subscription_period_advanced_at);
    }

    public function test_amount_mismatch_is_held_for_review_without_capturing_ledger(): void
    {
        [, $attempt, $payment] = $this->attemptWithLedger();
        $body = $this->eventBody('evt_mismatch_1', 'payment_intent.succeeded', $attempt->subscription, $attempt, [
            'id' => 'pi_recurring3', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => 1999, 'amount_received' => 1899, 'currency' => 'usd',
        ]);

        $result = $this->handler()->handle($body, $this->signature($body));

        self::assertSame('review_required', $result->status);
        self::assertSame('review_required', $attempt->fresh()->status);
        self::assertSame('pending', $payment->fresh()->status);
    }

    public function test_invalid_signature_is_rejected_before_event_is_stored(): void
    {
        [, $attempt] = $this->attemptWithLedger();
        $body = $this->eventBody('evt_invalid_1', 'payment_intent.succeeded', $attempt->subscription, $attempt, [
            'id' => 'pi_invalid', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => 1999, 'amount_received' => 1999, 'currency' => 'usd',
        ]);

        try {
            $this->handler()->handle($body, 't='.time().',v1='.str_repeat('0', 64));
            self::fail('Expected invalid Stripe signature to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('signature is invalid', $exception->getMessage());
        }

        $this->assertDatabaseCount('itmosoft_subscription_billing_webhook_events', 0);
    }

    private function attemptWithLedger(): array
    {
        $userClass = new class extends Model {
            protected $table = 'users';
            protected $guarded = [];
        };
        $user = $userClass->newQuery()->create(['name' => 'Stripe Webhook Test']);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Monthly', 'slug' => 'stripe-monthly-'.uniqid(), 'amount' => 1999,
            'currency' => 'USD', 'interval' => 'month', 'interval_count' => 1, 'is_active' => true,
        ]);
        $subscription = app(SubscriptionManager::class)->start($user, $plan);
        $subscription->forceFill([
            'next_billing_at' => now()->subMinute(),
            'current_period_ends_at' => now()->subMinute(),
            'provider_customer_reference' => 'cus_webhook_test',
            'provider_payment_method_reference' => 'pm_webhook_test',
        ])->save();
        $subscription->refresh();

        $attempt = app(SubscriptionBillingManager::class)->createAttempt($subscription, 'stripe-webhook-'.uniqid());
        $payment = app(PaymentManager::class)->create([
            'payable_type' => Subscription::class,
            'payable_id' => $subscription->getKey(),
            'reference' => 'SUB-WEBHOOK-'.strtoupper(bin2hex(random_bytes(4))),
            'gateway' => 'stripe',
            'payment_method' => 'card',
            'currency' => 'USD',
            'amount' => '19.99',
            'metadata' => [
                'subscription_id' => $subscription->getKey(),
                'subscription_billing_attempt_id' => $attempt->getKey(),
            ],
        ]);
        $attempt->forceFill(['metadata' => ['payments_ledger_id' => $payment->getKey()]])->save();

        return [$subscription, $attempt->fresh(), $payment];
    }

    private function handler(): StripeSubscriptionWebhookHandler
    {
        return new StripeSubscriptionWebhookHandler(
            new StripeWebhookSignatureVerifier(300),
            app(SubscriptionBillingManager::class),
            app(PaymentManager::class),
            new MoneyManager(new CurrencyPrecisionRegistry()),
        );
    }

    private function eventBody(string $eventId, string $eventType, Subscription $subscription, SubscriptionBillingAttempt $attempt, array $object): string
    {
        $object['customer'] = 'cus_webhook_test';
        $object['payment_method'] = 'pm_webhook_test';
        $object['metadata'] = [
            'subscription_id' => (string) $subscription->getKey(),
            'billing_attempt_id' => (string) $attempt->getKey(),
        ];
        return json_encode([
            'id' => $eventId,
            'type' => $eventType,
            'data' => ['object' => $object],
        ], JSON_THROW_ON_ERROR);
    }

    private function signature(string $body): string
    {
        $timestamp = time();
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_test_secret');
    }
}
