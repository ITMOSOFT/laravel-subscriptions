<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use ItmoSoft\Money\Services\CurrencyPrecisionRegistry;
use ItmoSoft\Money\Services\MoneyManager;
use ItmoSoft\Payments\Models\Payment;
use ItmoSoft\Payments\Services\PaymentManager;
use ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier;
use ItmoSoft\Subscriptions\Contracts\SubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionPlan;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionWebhookHandler;
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;
use ItmoSoft\Subscriptions\Services\SubscriptionManager;
use ItmoSoft\Subscriptions\Tests\TestCase;

final class StripeSubscriptionBillingIntegrationTest extends TestCase
{
    private const STRIPE_URL = 'https://api.stripe.com/v1/payment_intents';
    private const WEBHOOK_SECRET = 'whsec_phase6c_test';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('itmosoft-payments.gateways.stripe.enabled', true);
        config()->set('itmosoft-payments.gateways.stripe.secret_key', 'sk_test_phase6c');
        config()->set('itmosoft-payments.gateways.stripe.base_url', 'https://api.stripe.com');
        config()->set('itmosoft-payments.gateways.stripe.webhook_secret', self::WEBHOOK_SECRET);

        $this->app->singleton(MoneyManager::class, fn () => new MoneyManager(new CurrencyPrecisionRegistry()));
        $this->app->bind(SubscriptionPaymentCollector::class, fn ($app) => $app->make(StripeSubscriptionPaymentCollector::class));

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $this->artisan('migrate', ['--database' => 'testing']);
    }

    public function test_successful_stripe_collection_records_the_ledger_and_advances_the_period_once(): void
    {
        Http::fake([self::STRIPE_URL => Http::response([
            'id' => 'pi_phase6c_success', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => 1299, 'amount_received' => 1299, 'currency' => 'usd',
            'customer' => 'cus_phase6c', 'payment_method' => 'pm_phase6c',
        ], 200)]);

        $subscription = $this->dueSubscription();
        $before = $subscription->current_period_ends_at->timestamp;
        $billing = app(SubscriptionBillingManager::class);
        $attempt = $billing->createAttempt($subscription, 'phase6c-success-'.$subscription->getKey());
        $completed = $billing->collect($attempt);

        self::assertSame('succeeded', $completed->status);
        self::assertSame('pi_phase6c_success', $completed->gateway_reference);
        self::assertGreaterThan($before, $subscription->fresh()->current_period_ends_at->timestamp);

        $payment = Payment::query()->firstOrFail();
        self::assertSame('captured', $payment->status);
        self::assertSame('pi_phase6c_success', $payment->gateway_reference);
        self::assertSame((int) $attempt->getKey(), (int) $payment->metadata['subscription_billing_attempt_id']);
        self::assertSame(1, $payment->transactions()->count());

        $newPeriodEnd = $subscription->fresh()->current_period_ends_at->timestamp;
        $again = $billing->collect($attempt->fresh());
        self::assertSame('succeeded', $again->status);
        self::assertSame($newPeriodEnd, $subscription->fresh()->current_period_ends_at->timestamp);
        self::assertSame(1, Payment::query()->count());

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool =>
            $request->url() === self::STRIPE_URL
            && $request->hasHeader('Idempotency-Key', 'phase6c-success-'.$subscription->getKey())
            && $request['amount'] === 1299
            && $request['currency'] === 'usd'
            && $request['customer'] === 'cus_phase6c'
            && $request['payment_method'] === 'pm_phase6c'
            && $request['off_session'] === true
            && $request['capture_method'] === 'automatic'
        );
    }

    public function test_retryable_stripe_server_error_reuses_the_same_attempt_key_and_payment_ledger_row(): void
    {
        $sequence = Http::sequence()
            ->push(['error' => ['message' => 'Stripe temporarily unavailable.']], 500)
            ->push([
                'id' => 'pi_phase6c_recovered', 'object' => 'payment_intent', 'status' => 'succeeded',
                'amount' => 1299, 'amount_received' => 1299, 'currency' => 'usd',
            ], 200);
        Http::fake([self::STRIPE_URL => $sequence]);

        $subscription = $this->dueSubscription();
        $billing = app(SubscriptionBillingManager::class);
        $attempt = $billing->createAttempt($subscription, 'phase6c-retry-same-key');

        try {
            $billing->collect($attempt);
            self::fail('Expected a retryable Stripe gateway exception.');
        } catch (\ItmoSoft\Payments\Exceptions\GatewayException $exception) {
            self::assertTrue($exception->retryable);
            self::assertSame(500, $exception->httpStatus);
        }

        $failed = $attempt->fresh();
        self::assertSame('failed', $failed->status);
        self::assertTrue((bool) $failed->metadata['retry_same_key']);
        self::assertNotNull($failed->next_retry_at);

        $failed->forceFill(['next_retry_at' => now()->subMinute()])->save();
        $completed = $billing->collect($failed);

        self::assertSame('succeeded', $completed->status);
        self::assertSame(1, Payment::query()->count());
        self::assertSame(1, Payment::query()->firstOrFail()->transactions()->count());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', 'phase6c-retry-same-key'));
    }

    public function test_definitive_stripe_402_decline_requires_a_fresh_retry_key(): void
    {
        Http::fake([self::STRIPE_URL => Http::response(['error' => ['message' => 'Your card was declined.']], 402)]);

        $subscription = $this->dueSubscription();
        $billing = app(SubscriptionBillingManager::class);
        $attempt = $billing->createAttempt($subscription, 'phase6c-decline-original');
        $failed = $billing->collect($attempt);

        self::assertSame('failed', $failed->status);
        self::assertSame('stripe_payment_declined', $failed->failure_code);
        self::assertFalse((bool) $failed->metadata['retry_same_key']);
        self::assertNotNull($failed->next_retry_at);

        $payment = Payment::query()->firstOrFail();
        self::assertSame('failed', $payment->status);
        self::assertSame(1, $payment->transactions()->count());

        $failed->forceFill(['next_retry_at' => now()->subMinute()])->save();
        $retry = $billing->createRetryAttempt($failed, 'phase6c-decline-fresh-key');
        self::assertNotSame($failed->getKey(), $retry->getKey());
        self::assertSame('phase6c-decline-fresh-key', $retry->idempotency_key);
        self::assertArrayNotHasKey('payments_ledger_id', (array) $retry->metadata);
        Http::assertSentCount(1);
    }

    public function test_success_webhook_reconciles_a_non_final_collection_and_advances_only_once(): void
    {
        Http::fake([self::STRIPE_URL => Http::response([
            'id' => 'pi_phase6cwebhook', 'object' => 'payment_intent', 'status' => 'processing',
            'amount' => 1299, 'amount_received' => 0, 'currency' => 'usd',
        ], 200)]);

        $subscription = $this->dueSubscription();
        $before = $subscription->current_period_ends_at->timestamp;
        $billing = app(SubscriptionBillingManager::class);
        $attempt = $billing->createAttempt($subscription, 'phase6c-webhook-attempt');
        $pending = $billing->collect($attempt);

        self::assertSame('review_required', $pending->status);
        self::assertSame('pending', Payment::query()->firstOrFail()->status);

        $body = json_encode([
            'id' => 'evt_phase6c_success',
            'type' => 'payment_intent.succeeded',
            'data' => ['object' => [
                'id' => 'pi_phase6cwebhook', 'object' => 'payment_intent', 'status' => 'succeeded',
                'amount' => 1299, 'amount_received' => 1299, 'currency' => 'usd',
                'customer' => 'cus_phase6c', 'payment_method' => 'pm_phase6c',
                'metadata' => [
                    'subscription_id' => (string) $subscription->getKey(),
                    'billing_attempt_id' => (string) $attempt->getKey(),
                ],
            ]],
        ], JSON_THROW_ON_ERROR);

        $handler = new StripeSubscriptionWebhookHandler(
            new StripeWebhookSignatureVerifier(300),
            $billing,
            app(PaymentManager::class),
            app(MoneyManager::class),
        );

        $result = $handler->handle($body, $this->signature($body));
        self::assertSame('succeeded', $result->status, $result->message);
        self::assertSame('succeeded', $attempt->fresh()->status);
        self::assertSame('captured', Payment::query()->firstOrFail()->status);
        self::assertGreaterThan($before, $subscription->fresh()->current_period_ends_at->timestamp);

        $periodEnd = $subscription->fresh()->current_period_ends_at->timestamp;
        $duplicate = $handler->handle($body, $this->signature($body));
        self::assertSame('duplicate', $duplicate->status);
        self::assertSame($periodEnd, $subscription->fresh()->current_period_ends_at->timestamp);
        self::assertSame(1, Payment::query()->firstOrFail()->transactions()->count());
    }

    private function dueSubscription(): Subscription
    {
        $userClass = new class extends Model {
            protected $table = 'users';
            protected $guarded = [];
        };
        $user = $userClass->newQuery()->create(['name' => 'Phase 6C Billing Test']);

        $plan = SubscriptionPlan::query()->create([
            'name' => 'Phase 6C Monthly',
            'slug' => 'phase-6c-'.strtolower(bin2hex(random_bytes(4))),
            'amount' => 1299,
            'currency' => 'USD',
            'interval' => 'month',
            'interval_count' => 1,
            'is_active' => true,
        ]);

        $subscription = app(SubscriptionManager::class)->start($user, $plan);
        $subscription->forceFill([
            'next_billing_at' => now()->subMinute(),
            'current_period_ends_at' => now()->subMinute(),
            'provider_customer_reference' => 'cus_phase6c',
            'provider_payment_method_reference' => 'pm_phase6c',
        ])->save();

        return $subscription->refresh();
    }

    private function signature(string $body): string
    {
        $timestamp = time();
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, self::WEBHOOK_SECRET);
    }
}
