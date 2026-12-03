<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Services;

use ItmoSoft\Money\Services\MoneyManager;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Models\Payment;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Payments\Services\PaymentManager;
use ItmoSoft\Subscriptions\Contracts\SubscriptionPaymentCollector;
use ItmoSoft\Subscriptions\DTO\BillingResult;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;
use InvalidArgumentException;
use LogicException;

/** Collects a Stripe off-session charge and records it in the shared payments ledger. */
final class StripeSubscriptionPaymentCollector implements SubscriptionPaymentCollector
{
    public function __construct(
        private readonly PaymentGatewayResolver $gateways,
        private readonly PaymentManager $payments,
        private readonly MoneyManager $money,
    ) {
    }

    public function collect(
        Subscription $subscription,
        SubscriptionBillingAttempt $attempt,
        array $context = [],
    ): BillingResult {
        $customer = $subscription->provider_customer_reference;
        $paymentMethod = $subscription->provider_payment_method_reference;
        if (! is_string($customer) || trim($customer) === '' || ! is_string($paymentMethod) || trim($paymentMethod) === '') {
            return new BillingResult(false, 'failed', (int) $attempt->amount_minor, (string) $attempt->currency,
                failureCode: 'stripe_payment_method_missing',
                message: 'A Stripe customer and reusable payment method must be saved before recurring collection.');
        }

        $currency = strtoupper((string) $attempt->currency);
        $amountMinor = (int) $attempt->amount_minor;
        if ($amountMinor < 1) {
            throw new InvalidArgumentException('Subscription billing amount must be a positive minor-unit integer.');
        }

        // The current Payments ledger stores major units to two decimal places.
        // Zero- and two-decimal currencies are representable; three-decimal currencies are blocked
        // rather than silently rounded until the ledger receives its precision migration.
        if ($this->money->precision($currency) > 2) {
            throw new LogicException("Recurring collection for {$currency} is blocked until the Payments ledger supports three-decimal currencies.");
        }

        $payment = $this->paymentForAttempt($attempt, $currency, $amountMinor);
        if ($payment->status === 'captured') {
            return new BillingResult(true, 'succeeded', $amountMinor, $currency,
                paymentReference: (string) $payment->reference,
                gatewayReference: $payment->gateway_reference ? (string) $payment->gateway_reference : null,
                metadata: ['payment_id' => $payment->getKey(), 'recovered_from_ledger' => true]);
        }
        if ($payment->status !== 'pending') {
            return new BillingResult(false, 'unknown', $amountMinor, $currency,
                paymentReference: (string) $payment->reference,
                failureCode: 'payment_ledger_not_pending',
                message: 'The linked payment ledger entry is not pending; manual reconciliation is required.');
        }

        $gateway = $this->gateways->driver('stripe');
        $result = $gateway->authorize([
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'customer' => $customer,
            'payment_method' => $paymentMethod,
            'confirm' => true,
            'off_session' => true,
            'capture_method' => 'automatic',
            'idempotency_key' => (string) $attempt->idempotency_key,
            'metadata' => [
                'subscription_id' => (string) $subscription->getKey(),
                'billing_attempt_id' => (string) $attempt->getKey(),
            ],
        ]);

        if (! $result instanceof GatewayResult) {
            throw new LogicException('Stripe gateway returned an unsupported result type.');
        }

        if ($result->successful && $result->status === 'captured') {
            $recorded = $this->payments->capture($payment, [
                'gateway_reference' => $result->gatewayReference,
                'status' => 'captured',
                'payload' => $result->data,
                'message' => $result->message,
            ]);

            return new BillingResult(true, 'succeeded', $amountMinor, $currency,
                paymentReference: (string) $recorded->reference,
                gatewayReference: $result->gatewayReference,
                metadata: ['payment_id' => $recorded->getKey()]);
        }

        if ($result->status === 'pending' || in_array($result->data['status'] ?? null, ['requires_action', 'processing', 'requires_confirmation'], true)) {
            return new BillingResult(false, 'requires_action', $amountMinor, $currency,
                paymentReference: (string) $payment->reference,
                gatewayReference: $result->gatewayReference,
                failureCode: 'stripe_action_required',
                message: $result->message ?? 'Stripe did not confirm the off-session payment.',
                metadata: ['payment_id' => $payment->getKey(), 'stripe_status' => $result->data['status'] ?? $result->status]);
        }

        if (! $result->successful || $result->status === 'failed') {
            $this->payments->fail($payment, [
                'status' => 'failed',
                'gateway_reference' => $result->gatewayReference,
                'message' => $result->message,
                'payload' => $result->data,
            ]);
            return new BillingResult(false, 'failed', $amountMinor, $currency,
                paymentReference: (string) $payment->reference,
                gatewayReference: $result->gatewayReference,
                failureCode: 'stripe_payment_failed',
                message: $result->message ?? 'Stripe declined the recurring payment.',
                metadata: ['payment_id' => $payment->getKey()]);
        }

        return new BillingResult(false, 'unknown', $amountMinor, $currency,
            paymentReference: (string) $payment->reference,
            gatewayReference: $result->gatewayReference,
            failureCode: 'stripe_outcome_unrecognized',
            message: 'Stripe returned an unrecognized payment state; reconciliation is required.',
            metadata: ['payment_id' => $payment->getKey(), 'stripe_status' => $result->status]);
    }

    private function paymentForAttempt(SubscriptionBillingAttempt $attempt, string $currency, int $amountMinor): Payment
    {
        $metadata = (array) $attempt->metadata;
        $existingId = $metadata['payments_ledger_id'] ?? null;
        if ($existingId !== null) {
            return Payment::query()->findOrFail($existingId);
        }

        $majorAmount = (string) $this->money->ofMinor($amountMinor, $currency)->getAmount();
        $payment = $this->payments->create([
            'payable_type' => Subscription::class,
            'payable_id' => $attempt->subscription_id,
            'reference' => 'SUB-'.strtoupper(bin2hex(random_bytes(8))),
            'gateway' => 'stripe',
            'payment_method' => 'card',
            'currency' => $currency,
            'amount' => $majorAmount,
            'metadata' => [
                'subscription_id' => $attempt->subscription_id,
                'subscription_billing_attempt_id' => $attempt->getKey(),
                'idempotency_key' => $attempt->idempotency_key,
            ],
        ]);

        $attempt->forceFill(['metadata' => array_merge($metadata, ['payments_ledger_id' => $payment->getKey()])])->save();

        return $payment;
    }
}
