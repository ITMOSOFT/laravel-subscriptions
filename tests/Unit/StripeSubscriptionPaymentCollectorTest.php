<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Tests\Unit;

use ItmoSoft\Money\Services\CurrencyPrecisionRegistry;
use ItmoSoft\Money\Services\MoneyManager;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Payments\Services\PaymentManager;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;
use ItmoSoft\Subscriptions\Services\StripeSubscriptionPaymentCollector;
use InvalidArgumentException;
use LogicException;
use Mockery;
use PHPUnit\Framework\TestCase;

final class StripeSubscriptionPaymentCollectorTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_it_does_not_resolve_stripe_or_create_a_payment_without_a_saved_payment_method(): void
    {
        $gateways = Mockery::mock(PaymentGatewayResolver::class);
        $gateways->shouldNotReceive('driver');
        $payments = Mockery::mock(PaymentManager::class);
        $payments->shouldNotReceive('create');

        $attempt = new SubscriptionBillingAttempt();
        $attempt->setRawAttributes(['id' => 12, 'subscription_id' => 5, 'amount_minor' => 1299, 'currency' => 'USD', 'idempotency_key' => 'sub-attempt-1']);
        $subscription = new Subscription();
        $subscription->setRawAttributes(['id' => 5]);

        $collector = new StripeSubscriptionPaymentCollector($gateways, $payments, new MoneyManager(new CurrencyPrecisionRegistry()));
        $result = $collector->collect($subscription, $attempt);

        self::assertFalse($result->successful);
        self::assertSame('stripe_payment_method_missing', $result->failureCode);
    }

    public function test_it_rejects_a_non_positive_minor_unit_amount_before_creating_a_ledger_entry(): void
    {
        $gateways = Mockery::mock(PaymentGatewayResolver::class);
        $gateways->shouldNotReceive('driver');
        $payments = Mockery::mock(PaymentManager::class);
        $payments->shouldNotReceive('create');

        $attempt = new SubscriptionBillingAttempt();
        $attempt->setRawAttributes(['id' => 12, 'subscription_id' => 5, 'amount_minor' => 0, 'currency' => 'USD', 'idempotency_key' => 'sub-attempt-1']);
        $subscription = new Subscription();
        $subscription->setRawAttributes(['id' => 5, 'provider_customer_reference' => 'cus_123', 'provider_payment_method_reference' => 'pm_123']);

        $collector = new StripeSubscriptionPaymentCollector($gateways, $payments, new MoneyManager(new CurrencyPrecisionRegistry()));
        $this->expectException(InvalidArgumentException::class);
        $collector->collect($subscription, $attempt);
    }

    public function test_it_blocks_three_decimal_currencies_until_the_payments_ledger_supports_them(): void
    {
        $gateways = Mockery::mock(PaymentGatewayResolver::class);
        $gateways->shouldNotReceive('driver');
        $payments = Mockery::mock(PaymentManager::class);
        $payments->shouldNotReceive('create');

        $attempt = new SubscriptionBillingAttempt();
        $attempt->setRawAttributes(['id' => 12, 'subscription_id' => 5, 'amount_minor' => 1234, 'currency' => 'BHD', 'idempotency_key' => 'sub-attempt-1']);
        $subscription = new Subscription();
        $subscription->setRawAttributes(['id' => 5, 'provider_customer_reference' => 'cus_123', 'provider_payment_method_reference' => 'pm_123']);

        $collector = new StripeSubscriptionPaymentCollector($gateways, $payments, new MoneyManager(new CurrencyPrecisionRegistry()));
        $this->expectException(LogicException::class);
        $collector->collect($subscription, $attempt);
    }
}
