<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Tests\Unit;

use ItmoSoft\Money\Services\CurrencyPrecisionRegistry;
use ItmoSoft\Money\Services\MoneyManager;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Models\Payment;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Payments\Services\PaymentManager;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentCollector;
use PHPUnit\Framework\TestCase;
use Mockery;

final class StripeSubscriptionPaymentCollectorTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_it_collects_off_session_and_records_a_captured_payment_in_the_ledger(): void
    {
        $gateway = Mockery::mock(PaymentGateway::class);
        $gateway->shouldReceive('authorize')->once()->with(Mockery::on(fn (array $payload): bool =>
            $payload['amount_minor'] === 1299
            && $payload['currency'] === 'USD'
            && $payload['off_session'] === true
            && $payload['capture_method'] === 'automatic'
            && $payload['idempotency_key'] === 'sub-attempt-1'
        ))->andReturn(new GatewayResult(true, 'captured', 'pi_123', null, ['status' => 'succeeded']));

        $gateways = Mockery::mock(PaymentGatewayResolver::class);
        $gateways->shouldReceive('driver')->once()->with('stripe')->andReturn($gateway);

        $payment = new Payment();
        $payment->setRawAttributes(['id' => 77, 'reference' => 'SUB-LOCAL-77', 'status' => 'pending']);
        $recorded = clone $payment;
        $recorded->setAttribute('status', 'captured');
        $recorded->setAttribute('gateway_reference', 'pi_123');

        $payments = Mockery::mock(PaymentManager::class);
        $payments->shouldReceive('create')->once()->with(Mockery::on(fn (array $data): bool =>
            $data['amount'] === '12.99' && $data['currency'] === 'USD' && $data['gateway'] === 'stripe'
        ))->andReturn($payment);
        $payments->shouldReceive('capture')->once()->with($payment, Mockery::on(fn (array $data): bool =>
            $data['gateway_reference'] === 'pi_123' && $data['status'] === 'captured'
        ))->andReturn($recorded);

        $attempt = Mockery::mock(SubscriptionBillingAttempt::class)->makePartial();
        $attempt->setRawAttributes([
            'id' => 12, 'subscription_id' => 5, 'amount_minor' => 1299, 'currency' => 'USD',
            'idempotency_key' => 'sub-attempt-1', 'metadata' => [],
        ]);
        $attempt->shouldReceive('save')->once()->andReturn(true);

        $subscription = new Subscription();
        $subscription->setRawAttributes([
            'id' => 5,
            'provider_customer_reference' => 'cus_123',
            'provider_payment_method_reference' => 'pm_123',
        ]);

        $money = new MoneyManager(new CurrencyPrecisionRegistry());
        $collector = new StripeSubscriptionPaymentCollector($gateways, $payments, $money);
        $result = $collector->collect($subscription, $attempt);

        self::assertTrue($result->successful);
        self::assertSame('succeeded', $result->status);
        self::assertSame('SUB-LOCAL-77', $result->paymentReference);
        self::assertSame('pi_123', $result->gatewayReference);
    }

    public function test_it_does_not_call_stripe_without_a_saved_payment_method(): void
    {
        $gateways = Mockery::mock(PaymentGatewayResolver::class);
        $gateways->shouldNotReceive('driver');
        $payments = Mockery::mock(PaymentManager::class);
        $payments->shouldNotReceive('create');

        $attempt = new SubscriptionBillingAttempt();
        $attempt->setRawAttributes(['id' => 12, 'subscription_id' => 5, 'amount_minor' => 1299, 'currency' => 'USD']);
        $subscription = new Subscription();
        $subscription->setRawAttributes(['id' => 5]);

        $collector = new StripeSubscriptionPaymentCollector(
            $gateways,
            $payments,
            new MoneyManager(new CurrencyPrecisionRegistry()),
        );
        $result = $collector->collect($subscription, $attempt);

        self::assertFalse($result->successful);
        self::assertSame('stripe_payment_method_missing', $result->failureCode);
    }
}
