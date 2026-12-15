<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Services;

use Illuminate\Support\Facades\DB;
use ItmoSoft\Money\Services\MoneyManager;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Payments\Exceptions\GatewayException;
use ItmoSoft\Payments\Exceptions\InvalidPaymentState;
use ItmoSoft\Payments\Models\Payment;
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

    public function collect(Subscription $subscription, SubscriptionBillingAttempt $attempt, array $context = []): BillingResult
    {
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

        // Payments currently stores major-unit amounts to two decimal places.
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
                message: 'The linked payment ledger entry is not pending; manual reconciliation is required.',
                metadata: ['payment_id' => $payment->getKey()]);
        }

        $gateway = $this->gateways->driver('stripe');

        try {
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
        } catch (GatewayException $exception) {
            // Stripe HTTP 402 is a definitive payment decline, not an uncertain transport outcome.
            if ($exception->httpStatus === 402 && ! $exception->retryable) {
                try {
                    $failedPayment = $this->payments->fail($payment, [
                        'status' => 'failed',
                        'message' => $exception->getMessage(),
                        'payload' => ['gateway' => 'stripe', 'http_status' => 402, 'outcome' => 'definitive_payment_failure'],
                    ]);
                } catch (InvalidPaymentState) {
                    // A webhook may have reconciled the ledger while the request was in flight.
                    $payment = $payment->fresh();
                    if (! $payment instanceof Payment || $payment->status !== 'failed') {
                        return new BillingResult(false, 'unknown', $amountMinor, $currency,
                            paymentReference: (string) ($payment?->reference ?? ''),
                            failureCode: 'stripe_payment_outcome_conflict',
                            message: 'Stripe returned a decline but the local payment ledger changed concurrently; manual reconciliation is required.',
                            metadata: ['payment_id' => $payment?->getKey()]);
                    }
                    $failedPayment = $payment;
                }

                return new BillingResult(false, 'failed', $amountMinor, $currency,
                    paymentReference: (string) $failedPayment->reference,
                    gatewayReference: $failedPayment->gateway_reference ? (string) $failedPayment->gateway_reference : null,
                    failureCode: 'stripe_payment_declined',
                    message: $exception->getMessage(),
                    metadata: ['payment_id' => $failedPayment->getKey(), 'stripe_http_status' => 402,
                        'retry_requires_new_idempotency_key' => true]);
            }

            // Other non-retryable request errors need review. Retryable network/rate-limit/server
            // errors are rethrown so SubscriptionBillingManager preserves the original key.
            if (! $exception->retryable) {
                return new BillingResult(false, 'unknown', $amountMinor, $currency,
                    paymentReference: (string) $payment->reference,
                    failureCode: 'stripe_request_rejected',
                    message: $exception->getMessage(),
                    metadata: ['payment_id' => $payment->getKey(), 'stripe_http_status' => $exception->httpStatus]);
            }

            throw $exception;
        }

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
        return DB::transaction(function () use ($attempt, $currency, $amountMinor): Payment {
            // Lock and re-read the attempt so stale/concurrent workers reuse one local ledger row.
            $lockedAttempt = SubscriptionBillingAttempt::query()->lockForUpdate()->findOrFail($attempt->getKey());
            $metadata = (array) $lockedAttempt->metadata;
            $existingId = $metadata['payments_ledger_id'] ?? null;

            if ($existingId !== null) {
                return Payment::query()->lockForUpdate()->findOrFail($existingId);
            }

            $majorAmount = (string) $this->money->ofMinor($amountMinor, $currency)->getAmount();
            $payment = $this->payments->create([
                'payable_type' => Subscription::class,
                'payable_id' => $lockedAttempt->subscription_id,
                'reference' => 'SUB-'.strtoupper(bin2hex(random_bytes(8))),
                'gateway' => 'stripe',
                'payment_method' => 'card',
                'currency' => $currency,
                'amount' => $majorAmount,
                'metadata' => [
                    'subscription_id' => $lockedAttempt->subscription_id,
                    'subscription_billing_attempt_id' => $lockedAttempt->getKey(),
                    'idempotency_key' => $lockedAttempt->idempotency_key,
                ],
            ]);

            $lockedAttempt->forceFill([
                'metadata' => array_merge($metadata, ['payments_ledger_id' => $payment->getKey()]),
            ])->save();

            return $payment;
        });
    }
}
