<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingWebhookEvent;
use ItmoSoft\Subscriptions\Models\SubscriptionPlan;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentMethodManager;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionSetupWebhookHandler;
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;
use ItmoSoft\Subscriptions\Services\SubscriptionManager;
use ItmoSoft\Subscriptions\Tests\TestCase;
use InvalidArgumentException;
use LogicException;

final class StripeSubscriptionSetupIntegrationTest extends TestCase
{
    private const WEBHOOK_SECRET = 'whsec_setup_test_secret';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('itmosoft-payments.gateways.stripe.webhook_secret', self::WEBHOOK_SECRET);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $this->artisan('migrate', ['--database' => 'testing']);
    }

    public function test_begin_setup_uses_persisted_customer_and_saves_pending_setup_intent(): void
    {
        $subscription = $this->subscription();
        $gateway = new PhaseSixFakeStripeGateway();
        $gateway->responses['createSetupIntent'] = new GatewayResult(true, 'created', 'seti_setup123', null, [
            'id' => 'seti_setup123',
            'client_secret' => 'seti_setup123_secret_test',
            'status' => 'requires_payment_method',
        ]);
        $this->bindGateway($gateway);

        $result = app(StripeSubscriptionPaymentMethodManager::class)->beginSetup(
            $subscription,
            ['idempotency_key' => 'setup-sub-'.$subscription->id],
        );

        self::assertSame('seti_setup123', $result->setupIntentId);
        self::assertSame('seti_setup123_secret_test', $result->gatewayResult->data['client_secret']);
        self::assertSame('seti_setup123', $subscription->fresh()->metadata['stripe_pending_setup_intent_id']);
        self::assertSame('stripe', $subscription->fresh()->provider);
        self::assertSame([
            'customer' => 'cus_subscription_1',
            'usage' => 'off_session',
            'payment_method_types' => ['card'],
            'metadata' => ['subscription_id' => (string) $subscription->id],
            'idempotency_key' => 'setup-sub-'.$subscription->id,
        ], $gateway->calls[0]['payload']);
    }

    public function test_begin_setup_rejects_missing_customer_before_contacting_gateway(): void
    {
        $subscription = $this->subscription(customer: null);
        $resolver = new PhaseSixFakeGatewayResolver(new PhaseSixFakeStripeGateway());
        $this->app->instance(PaymentGatewayResolver::class, $resolver);

        try {
            app(StripeSubscriptionPaymentMethodManager::class)->beginSetup($subscription);
            self::fail('Expected missing Stripe customer to be rejected.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('Stripe customer', $exception->getMessage());
        }

        self::assertSame(0, $resolver->calls);
    }

    public function test_begin_setup_rejects_non_stripe_provider(): void
    {
        $subscription = $this->subscription(provider: 'paypal');
        $resolver = new PhaseSixFakeGatewayResolver(new PhaseSixFakeStripeGateway());
        $this->app->instance(PaymentGatewayResolver::class, $resolver);

        try {
            app(StripeSubscriptionPaymentMethodManager::class)->beginSetup($subscription);
            self::fail('Expected non-Stripe provider to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('different payment provider', $exception->getMessage());
        }

        self::assertSame(0, $resolver->calls);
    }

    public function test_verified_success_webhook_persists_card_only_after_retrieving_and_checking_customer_ownership(): void
    {
        $subscription = $this->subscription();
        $this->pendingSetup($subscription, 'seti_setup456');

        $gateway = new PhaseSixFakeStripeGateway();
        $gateway->responses['retrievePaymentMethod'] = new GatewayResult(true, 'retrieved', 'pm_card456', null, [
            'id' => 'pm_card456',
            'type' => 'card',
            'customer' => 'cus_subscription_1',
            'card' => ['brand' => 'visa', 'last4' => '4242'],
        ]);
        $this->bindGateway($gateway);

        $body = $this->setupEvent('evt_setup_success_1', 'setup_intent.succeeded', $subscription, 'seti_setup456', 'cus_subscription_1', 'pm_card456');
        $result = $this->handler()->handle($body, $this->signature($body));

        self::assertSame('succeeded', $result->status);
        self::assertSame('pm_card456', $subscription->fresh()->provider_payment_method_reference);
        self::assertArrayNotHasKey('stripe_pending_setup_intent_id', $subscription->fresh()->metadata);
        $this->assertDatabaseCount('itmosoft_subscription_billing_webhook_events', 1);
        self::assertNotNull(SubscriptionBillingWebhookEvent::query()->first()->processed_at);
        self::assertSame('retrievePaymentMethod', $gateway->calls[0]['method']);
    }

    public function test_setup_webhook_does_not_save_payment_method_when_retrieved_customer_does_not_match(): void
    {
        $subscription = $this->subscription();
        $this->pendingSetup($subscription, 'seti_setup789');

        $gateway = new PhaseSixFakeStripeGateway();
        $gateway->responses['retrievePaymentMethod'] = new GatewayResult(true, 'retrieved', 'pm_foreign789', null, [
            'id' => 'pm_foreign789',
            'type' => 'card',
            'customer' => 'cus_someone_else',
        ]);
        $this->bindGateway($gateway);

        $body = $this->setupEvent('evt_setup_foreign_1', 'setup_intent.succeeded', $subscription, 'seti_setup789', 'cus_subscription_1', 'pm_foreign789');
        $result = $this->handler()->handle($body, $this->signature($body));

        self::assertSame('review_required', $result->status);
        self::assertNull($subscription->fresh()->provider_payment_method_reference);
        self::assertSame('seti_setup789', $subscription->fresh()->metadata['stripe_pending_setup_intent_id']);
    }

    public function test_setup_webhook_duplicate_event_does_not_retrieve_payment_method_twice(): void
    {
        $subscription = $this->subscription();
        $this->pendingSetup($subscription, 'seti_duplicate123');

        $gateway = new PhaseSixFakeStripeGateway();
        $gateway->responses['retrievePaymentMethod'] = new GatewayResult(true, 'retrieved', 'pm_duplicate123', null, [
            'id' => 'pm_duplicate123',
            'type' => 'card',
            'customer' => 'cus_subscription_1',
        ]);
        $this->bindGateway($gateway);

        $body = $this->setupEvent('evt_setup_duplicate_1', 'setup_intent.succeeded', $subscription, 'seti_duplicate123', 'cus_subscription_1', 'pm_duplicate123');
        $first = $this->handler()->handle($body, $this->signature($body));
        $second = $this->handler()->handle($body, $this->signature($body));

        self::assertSame('succeeded', $first->status);
        self::assertSame('duplicate', $second->status);
        self::assertSame('pm_duplicate123', $subscription->fresh()->provider_payment_method_reference);
        self::assertCount(1, $gateway->calls);
        $this->assertDatabaseCount('itmosoft_subscription_billing_webhook_events', 1);
    }

    public function test_setup_failed_webhook_clears_only_matching_pending_setup(): void
    {
        $subscription = $this->subscription(savedMethod: 'pm_existing123');
        $this->pendingSetup($subscription, 'seti_failed123');
        $gateway = new PhaseSixFakeStripeGateway();
        $this->bindGateway($gateway);

        $body = $this->setupEvent('evt_setup_failed_1', 'setup_intent.setup_failed', $subscription, 'seti_failed123', 'cus_subscription_1', null, 'requires_payment_method');
        $result = $this->handler()->handle($body, $this->signature($body));

        self::assertSame('failed', $result->status);
        self::assertSame('pm_existing123', $subscription->fresh()->provider_payment_method_reference);
        self::assertArrayNotHasKey('stripe_pending_setup_intent_id', $subscription->fresh()->metadata);
        self::assertSame([], $gateway->calls);
    }

    public function test_invalid_signature_is_rejected_before_inbox_persistence(): void
    {
        $subscription = $this->subscription();
        $this->pendingSetup($subscription, 'seti_invalid123');
        $body = $this->setupEvent('evt_setup_invalid_1', 'setup_intent.succeeded', $subscription, 'seti_invalid123', 'cus_subscription_1', 'pm_invalid123');

        try {
            $this->handler()->handle($body, 't='.time().',v1='.str_repeat('0', 64));
            self::fail('Expected invalid Stripe signature to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('signature is invalid', $exception->getMessage());
        }

        $this->assertDatabaseCount('itmosoft_subscription_billing_webhook_events', 0);
    }

    public function test_list_saved_methods_uses_only_persisted_customer_reference(): void
    {
        $subscription = $this->subscription();
        $gateway = new PhaseSixFakeStripeGateway();
        $gateway->responses['listPaymentMethods'] = new GatewayResult(true, 'listed', null, null, [
            'data' => [['id' => 'pm_listed123', 'type' => 'card']],
        ]);
        $this->bindGateway($gateway);

        $result = app(StripeSubscriptionPaymentMethodManager::class)->listSavedPaymentMethods($subscription);

        self::assertTrue($result->successful);
        self::assertSame('pm_listed123', $result->data['data'][0]['id']);
        self::assertSame([
            'customer' => 'cus_subscription_1',
            'type' => 'card',
            'limit' => 100,
        ], $gateway->calls[0]['payload']);
    }

    public function test_remove_saved_method_verifies_customer_before_detaching_and_clearing_reference(): void
    {
        $subscription = $this->subscription(savedMethod: 'pm_remove123');
        $gateway = new PhaseSixFakeStripeGateway();
        $gateway->responses['retrievePaymentMethod'] = new GatewayResult(true, 'retrieved', 'pm_remove123', null, [
            'id' => 'pm_remove123',
            'type' => 'card',
            'customer' => 'cus_subscription_1',
        ]);
        $gateway->responses['detachPaymentMethod'] = new GatewayResult(true, 'detached', 'pm_remove123', null, [
            'id' => 'pm_remove123',
            'customer' => null,
        ]);
        $this->bindGateway($gateway);

        $result = app(StripeSubscriptionPaymentMethodManager::class)->removeSavedPaymentMethod($subscription, 'pm_remove123');

        self::assertTrue($result->successful);
        self::assertNull($subscription->fresh()->provider_payment_method_reference);
        self::assertSame(['retrievePaymentMethod', 'detachPaymentMethod'], array_column($gateway->calls, 'method'));
    }

    public function test_remove_saved_method_rejects_method_not_saved_on_subscription(): void
    {
        $subscription = $this->subscription(savedMethod: 'pm_current123');
        $gateway = new PhaseSixFakeStripeGateway();
        $resolver = new PhaseSixFakeGatewayResolver($gateway);
        $this->app->instance(PaymentGatewayResolver::class, $resolver);

        try {
            app(StripeSubscriptionPaymentMethodManager::class)->removeSavedPaymentMethod($subscription, 'pm_other123');
            self::fail('Expected an unsaved PaymentMethod to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('not the one saved', $exception->getMessage());
        }

        self::assertSame(0, $resolver->calls);
        self::assertSame([], $gateway->calls);
    }

    public function test_remove_saved_method_rejects_malformed_payment_method_id(): void
    {
        $subscription = $this->subscription(savedMethod: 'pm_saved123');
        $gateway = new PhaseSixFakeStripeGateway();
        $resolver = new PhaseSixFakeGatewayResolver($gateway);
        $this->app->instance(PaymentGatewayResolver::class, $resolver);

        try {
            app(StripeSubscriptionPaymentMethodManager::class)->removeSavedPaymentMethod($subscription, 'not-a-stripe-method');
            self::fail('Expected malformed PaymentMethod ID to be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('invalid', $exception->getMessage());
        }

        self::assertSame(0, $resolver->calls);
        self::assertSame([], $gateway->calls);
    }

    public function test_cancel_pending_setup_clears_pending_reference_but_preserves_saved_method(): void
    {
        $subscription = $this->subscription(savedMethod: 'pm_existing789');
        $this->pendingSetup($subscription, 'seti_cancel789');

        $gateway = new PhaseSixFakeStripeGateway();
        $gateway->responses['cancelSetupIntent'] = new GatewayResult(true, 'canceled', 'seti_cancel789');
        $this->bindGateway($gateway);

        $result = app(StripeSubscriptionPaymentMethodManager::class)->cancelPendingSetup($subscription);

        self::assertTrue($result->successful);
        self::assertSame('pm_existing789', $subscription->fresh()->provider_payment_method_reference);
        self::assertArrayNotHasKey('stripe_pending_setup_intent_id', $subscription->fresh()->metadata);
        self::assertSame('cancelSetupIntent', $gateway->calls[0]['method']);
    }

    private function subscription(
        ?string $customer = 'cus_subscription_1',
        ?string $provider = 'stripe',
        ?string $savedMethod = null,
    ): Subscription {
        $userClass = new class extends Model {
            protected $table = 'users';
            protected $guarded = [];
        };
        $user = $userClass->newQuery()->create(['name' => 'Setup Integration Test']);
        $plan = SubscriptionPlan::query()->create([
            'name' => 'Setup monthly',
            'slug' => 'setup-monthly-'.bin2hex(random_bytes(4)),
            'amount' => 2500,
            'currency' => 'USD',
            'interval' => 'month',
            'interval_count' => 1,
            'is_active' => true,
        ]);

        $subscription = app(SubscriptionManager::class)->start($user, $plan);
        $subscription->forceFill([
            'provider' => $provider,
            'provider_customer_reference' => $customer,
            'provider_payment_method_reference' => $savedMethod,
            'metadata' => [],
        ])->save();

        return $subscription->refresh();
    }

    private function pendingSetup(Subscription $subscription, string $setupIntentId): void
    {
        $metadata = (array) $subscription->metadata;
        $metadata['stripe_pending_setup_intent_id'] = $setupIntentId;
        $subscription->forceFill(['metadata' => $metadata])->save();
        $subscription->refresh();
    }

    private function bindGateway(PhaseSixFakeStripeGateway $gateway): void
    {
        $this->app->instance(PaymentGatewayResolver::class, new PhaseSixFakeGatewayResolver($gateway));
    }

    private function handler(): StripeSubscriptionSetupWebhookHandler
    {
        return new StripeSubscriptionSetupWebhookHandler(
            new StripeWebhookSignatureVerifier(300),
            app(SubscriptionBillingManager::class),
            app(StripeSubscriptionPaymentMethodManager::class),
            app(PaymentGatewayResolver::class),
        );
    }

    private function setupEvent(
        string $eventId,
        string $eventType,
        Subscription $subscription,
        string $setupIntentId,
        string $customer,
        ?string $paymentMethod,
        string $status = 'succeeded',
    ): string {
        return json_encode([
            'id' => $eventId,
            'type' => $eventType,
            'data' => [
                'object' => [
                    'id' => $setupIntentId,
                    'object' => 'setup_intent',
                    'status' => $status,
                    'usage' => 'off_session',
                    'customer' => $customer,
                    'payment_method' => $paymentMethod,
                    'metadata' => ['subscription_id' => (string) $subscription->id],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function signature(string $body): string
    {
        $timestamp = time();
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, self::WEBHOOK_SECRET);
    }
}

/**
 * Test fake deliberately exposes the Phase 6A Stripe methods in addition to
 * PaymentGateway's stable four-method contract. This matches the concrete
 * StripeGateway API without widening the public PaymentGateway interface.
 */
final class PhaseSixFakeStripeGateway implements PaymentGateway
{
    /** @var array<string, GatewayResult> */
    public array $responses = [];

    /** @var list<array{method:string,payload:array<string,mixed>}> */
    public array $calls = [];

    public function authorize(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function capture(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function cancel(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function refund(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function createSetupIntent(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function retrieveSetupIntent(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function cancelSetupIntent(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function listPaymentMethods(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function retrievePaymentMethod(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }
    public function detachPaymentMethod(array $payload): GatewayResult { return $this->response(__FUNCTION__, $payload); }

    private function response(string $method, array $payload): GatewayResult
    {
        $this->calls[] = ['method' => $method, 'payload' => $payload];

        return $this->responses[$method]
            ?? new GatewayResult(false, 'not_configured', null, "No fake response configured for {$method}.");
    }
}

final class PhaseSixFakeGatewayResolver implements PaymentGatewayResolver
{
    public int $calls = 0;

    public function __construct(private readonly PhaseSixFakeStripeGateway $gateway)
    {
    }

    public function driver(string $name): PaymentGateway
    {
        $this->calls++;

        if ($name !== 'stripe') {
            throw new InvalidArgumentException('Unexpected gateway requested by test: '.$name);
        }

        return $this->gateway;
    }
}
