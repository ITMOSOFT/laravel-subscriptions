<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Services;

use Illuminate\Support\Facades\DB;
use ItmoSoft\Money\Services\MoneyManager;
use ItmoSoft\Payments\Models\Payment;
use ItmoSoft\Payments\Services\PaymentManager;
use ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier;
use ItmoSoft\Subscriptions\DTO\BillingResult;
use ItmoSoft\Subscriptions\DTO\StripeWebhookResult;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingWebhookEvent;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/** Verifies and reconciles Stripe PaymentIntent webhooks for subscription billing attempts. */
final class StripeSubscriptionWebhookHandler
{
    public function __construct(
        private readonly StripeWebhookSignatureVerifier $verifier,
        private readonly SubscriptionBillingManager $billing,
        private readonly PaymentManager $payments,
        private readonly MoneyManager $money,
    ) {
    }

    /**
     * Verify the exact raw body, persist a minimal event envelope, and reconcile it idempotently.
     * Unmatched subscription events remain unprocessed for manual correlation.
     */
    public function handle(string $rawPayload, string $signature, ?string $secret = null): StripeWebhookResult
    {
        $secret ??= (string) config('itmosoft-payments.gateways.stripe.webhook_secret', '');
        if ($secret === '') {
            throw new RuntimeException('Stripe webhook secret is not configured.');
        }
        if (! $this->verifier->verify($rawPayload, $signature, $secret)) {
            throw new InvalidArgumentException('Stripe webhook signature is invalid or outside the allowed timestamp tolerance.');
        }

        try {
            $event = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Stripe webhook body must be valid JSON.', previous: $exception);
        }

        $eventId = $event['id'] ?? null;
        $eventType = $event['type'] ?? null;
        $object = $event['data']['object'] ?? null;
        if (! is_string($eventId) || trim($eventId) === '' || ! is_string($eventType) || trim($eventType) === '' || ! is_array($object)) {
            throw new InvalidArgumentException('Stripe webhook envelope is missing id, type or data.object.');
        }

        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        $attemptValue = $metadata['billing_attempt_id'] ?? null;
        $attemptId = (is_int($attemptValue) || (is_string($attemptValue) && ctype_digit($attemptValue)))
            ? (int) $attemptValue : null;
        $subscriptionValue = $metadata['subscription_id'] ?? null;
        $hasSubscriptionMetadata = $subscriptionValue !== null && (string) $subscriptionValue !== '';
        $attempt = $attemptId ? SubscriptionBillingAttempt::query()->find($attemptId) : null;

        $safePayload = $this->safePayload($eventId, $eventType, $object, $metadata);
        $inbox = $this->billing->recordWebhook('stripe', $eventId, $eventType, $safePayload, $attempt?->getKey());

        return DB::transaction(function () use ($inbox, $eventId, $eventType, $object, $metadata, $attemptId, $attempt, $subscriptionValue, $hasSubscriptionMetadata): StripeWebhookResult {
            $lockedEvent = SubscriptionBillingWebhookEvent::query()->lockForUpdate()->findOrFail($inbox->getKey());
            if ($lockedEvent->processed_at !== null) {
                return new StripeWebhookResult('duplicate', $eventId, $eventType, $lockedEvent->billing_attempt_id, 'This Stripe event has already been processed.');
            }

            if ($attemptId === null) {
                if ($hasSubscriptionMetadata) {
                    return new StripeWebhookResult('unmatched', $eventId, $eventType, null, 'Subscription metadata exists but billing_attempt_id is missing or invalid.');
                }
                $this->billing->markWebhookProcessed($lockedEvent);
                return new StripeWebhookResult('ignored', $eventId, $eventType, null, 'The event is not associated with a subscription billing attempt.');
            }

            if (! $attempt instanceof SubscriptionBillingAttempt) {
                return new StripeWebhookResult('unmatched', $eventId, $eventType, $attemptId, 'The referenced billing attempt does not exist; the event was retained for reconciliation.');
            }

            if ((string) $subscriptionValue !== (string) $attempt->subscription_id) {
                $result = $this->review($attempt, $eventId, $eventType, 'stripe_subscription_mismatch', 'Stripe event subscription metadata does not match the billing attempt.');
                $this->billing->markWebhookProcessed($lockedEvent);
                return $result;
            }

            if ($lockedEvent->billing_attempt_id === null) {
                $lockedEvent->billing_attempt_id = $attempt->getKey();
                $lockedEvent->save();
            }

            $result = match ($eventType) {
                'payment_intent.succeeded' => $this->handleSucceeded($attempt, $object, $eventId, $eventType),
                'payment_intent.payment_failed' => $this->handleFailed($attempt, $object, $eventId, $eventType),
                'payment_intent.processing', 'payment_intent.requires_action' => $this->handleUnconfirmed($attempt, $object, $eventId, $eventType),
                default => new StripeWebhookResult('ignored', $eventId, $eventType, $attemptId, 'This Stripe event type is not handled by subscription billing.'),
            };

            $this->billing->markWebhookProcessed($lockedEvent);
            return $result;
        });
    }

    private function handleSucceeded(SubscriptionBillingAttempt $attempt, array $object, string $eventId, string $eventType): StripeWebhookResult
    {
        $intentId = $object['id'] ?? null;
        $amountReceived = $object['amount_received'] ?? null;
        $currency = strtoupper((string) ($object['currency'] ?? ''));
        if (! is_string($intentId) || ! preg_match('/^pi_[A-Za-z0-9]+$/', $intentId)
            || ($object['status'] ?? null) !== 'succeeded'
            || ! is_int($amountReceived) || $amountReceived < 1
            || $currency === '') {
            return $this->review($attempt, $eventId, $eventType, 'stripe_payment_payload_invalid', 'Stripe success event is missing a valid PaymentIntent ID, amount_received or currency.');
        }

        $referenceMismatch = $this->providerReferencesMismatch($attempt, $object);
        if ($referenceMismatch !== null) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_provider_reference_mismatch', $referenceMismatch);
        }

        if ($attempt->gateway_reference !== null && $attempt->gateway_reference !== $intentId) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_attempt_reference_mismatch', 'The billing attempt is already linked to a different Stripe PaymentIntent.');
        }

        if ($amountReceived !== (int) $attempt->amount_minor || $currency !== strtoupper($attempt->currency)) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_payment_mismatch', 'Stripe captured amount or currency does not match the subscription billing attempt.', [
                'stripe_amount_received' => $amountReceived,
                'stripe_currency' => $currency,
            ]);
        }

        $payment = $this->paymentForAttempt($attempt, $eventId, $eventType);
        if ($payment instanceof StripeWebhookResult) {
            return $payment;
        }

        if ($payment->gateway_reference !== null && $payment->gateway_reference !== $intentId) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_payment_reference_mismatch', 'The local payment ledger is already linked to a different Stripe PaymentIntent.');
        }

        if ($payment->status === 'captured') {
            if ($payment->gateway_reference !== $intentId) {
                return $this->review($attempt, $eventId, $eventType, 'stripe_captured_ledger_reference_missing', 'The ledger is captured but does not identify this Stripe PaymentIntent.');
            }
        } elseif (in_array($payment->status, ['pending', 'authorized'], true)) {
            $majorAmount = (string) $this->money->ofMinor((int) $attempt->amount_minor, $currency)->getAmount();
            $payment = $this->payments->capture($payment, [
                'amount' => $majorAmount,
                'gateway_reference' => $intentId,
                'status' => 'captured',
                'message' => 'Confirmed by verified Stripe payment_intent.succeeded webhook.',
                'payload' => ['stripe_event_id' => $eventId, 'stripe_event_type' => $eventType],
            ]);
        } else {
            return $this->review($attempt, $eventId, $eventType, 'stripe_ledger_state_conflict', 'The local payment ledger is not in a capturable state.');
        }

        $billingResult = new BillingResult(
            successful: true,
            status: 'succeeded',
            amountMinor: $amountReceived,
            currency: $currency,
            paymentReference: (string) $payment->reference,
            gatewayReference: $intentId,
            metadata: ['stripe_event_id' => $eventId, 'stripe_event_type' => $eventType, 'payment_id' => $payment->getKey()],
        );
        $completed = $this->billing->reconcileVerifiedWebhookSuccess($attempt, $billingResult);
        $status = ($completed->metadata['reconciliation_required'] ?? false) ? 'review_required' : 'succeeded';

        return new StripeWebhookResult($status, $eventId, $eventType, (int) $attempt->getKey(), $status === 'succeeded' ? 'Stripe payment and subscription billing attempt reconciled.' : 'Payment captured; subscription period requires manual reconciliation.');
    }

    private function handleFailed(SubscriptionBillingAttempt $attempt, array $object, string $eventId, string $eventType): StripeWebhookResult
    {
        $intentId = $object['id'] ?? null;
        $amount = $object['amount'] ?? null;
        $currency = strtoupper((string) ($object['currency'] ?? ''));
        if (! is_string($intentId) || ! preg_match('/^pi_[A-Za-z0-9]+$/', $intentId)
            || ! is_int($amount) || $amount < 1 || $currency === '') {
            return $this->review($attempt, $eventId, $eventType, 'stripe_payment_payload_invalid', 'Stripe failure event is missing a valid PaymentIntent ID, amount or currency.');
        }
        $referenceMismatch = $this->providerReferencesMismatch($attempt, $object);
        if ($referenceMismatch !== null) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_provider_reference_mismatch', $referenceMismatch);
        }
        if ($attempt->gateway_reference !== null && $attempt->gateway_reference !== $intentId) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_attempt_reference_mismatch', 'The billing attempt is already linked to a different Stripe PaymentIntent.');
        }
        if ($amount !== (int) $attempt->amount_minor || $currency !== strtoupper($attempt->currency)) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_payment_mismatch', 'Stripe failed-payment amount or currency does not match the billing attempt.');
        }

        $payment = $this->paymentForAttempt($attempt, $eventId, $eventType);
        if ($payment instanceof StripeWebhookResult) {
            return $payment;
        }
        if ($payment->status === 'captured') {
            return $this->review($attempt, $eventId, $eventType, 'stripe_failure_after_capture', 'Stripe reported a failure for a payment already captured in the local ledger.');
        }
        if (in_array($payment->status, ['pending', 'authorized'], true)) {
            $error = is_array($object['last_payment_error'] ?? null) ? $object['last_payment_error'] : [];
            $this->payments->fail($payment, [
                'status' => 'failed',
                'gateway_reference' => $intentId,
                'message' => isset($error['code']) ? 'Stripe payment failed: '.$error['code'] : 'Stripe payment failed.',
                'payload' => ['stripe_event_id' => $eventId, 'stripe_event_type' => $eventType],
            ]);
        } elseif ($payment->status !== 'failed') {
            return $this->review($attempt, $eventId, $eventType, 'stripe_ledger_state_conflict', 'The local payment ledger is not in a fail-able state.');
        }

        $error = is_array($object['last_payment_error'] ?? null) ? $object['last_payment_error'] : [];
        $failed = $this->billing->reconcileVerifiedWebhookFailure(
            $attempt,
            isset($error['code']) ? (string) $error['code'] : 'stripe_payment_failed',
            'Stripe confirmed that the recurring PaymentIntent failed.',
            ['stripe_event_id' => $eventId, 'stripe_event_type' => $eventType, 'stripe_payment_intent_id' => $intentId],
        );

        $status = match ($failed->status) {
            'succeeded' => 'duplicate',
            'review_required' => 'review_required',
            default => 'failed',
        };
        return new StripeWebhookResult($status, $eventId, $eventType, (int) $attempt->getKey(), 'Stripe payment failure reconciled.');
    }

    private function handleUnconfirmed(SubscriptionBillingAttempt $attempt, array $object, string $eventId, string $eventType): StripeWebhookResult
    {
        $amount = $object['amount'] ?? null;
        $currency = strtoupper((string) ($object['currency'] ?? ''));
        $referenceMismatch = $this->providerReferencesMismatch($attempt, $object);
        if ($referenceMismatch !== null) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_provider_reference_mismatch', $referenceMismatch);
        }
        if (! is_int($amount) || $amount !== (int) $attempt->amount_minor || $currency !== strtoupper($attempt->currency)) {
            return $this->review($attempt, $eventId, $eventType, 'stripe_payment_mismatch', 'Stripe pending/action-required event does not match the billing attempt.');
        }

        return $this->review(
            $attempt,
            $eventId,
            $eventType,
            'stripe_payment_unconfirmed',
            'Stripe has not confirmed a final successful or failed payment outcome.',
            ['stripe_payment_intent_id' => $object['id'] ?? null],
        );
    }

    private function providerReferencesMismatch(SubscriptionBillingAttempt $attempt, array $object): ?string
    {
        $subscription = $attempt->subscription;
        if ($subscription === null) {
            return 'The billing attempt is not linked to a subscription.';
        }

        $expectedCustomer = $subscription->provider_customer_reference;
        $actualCustomer = $object['customer'] ?? null;
        if (is_array($actualCustomer)) {
            $actualCustomer = $actualCustomer['id'] ?? null;
        }
        if (! is_string($expectedCustomer) || $expectedCustomer === '' || $actualCustomer !== $expectedCustomer) {
            return 'The Stripe customer reference does not match the subscription.';
        }

        $expectedPaymentMethod = $subscription->provider_payment_method_reference;
        $actualPaymentMethod = $object['payment_method'] ?? null;
        if (is_array($actualPaymentMethod)) {
            $actualPaymentMethod = $actualPaymentMethod['id'] ?? null;
        }
        if (! is_string($expectedPaymentMethod) || $expectedPaymentMethod === '' || $actualPaymentMethod !== $expectedPaymentMethod) {
            return 'The Stripe payment-method reference does not match the subscription.';
        }

        return null;
    }

    private function paymentForAttempt(SubscriptionBillingAttempt $attempt, string $eventId, string $eventType): Payment|StripeWebhookResult
    {
        $ledgerId = $attempt->metadata['payments_ledger_id'] ?? null;
        if (! is_int($ledgerId) && !(is_string($ledgerId) && ctype_digit($ledgerId))) {
            return $this->review($attempt, $eventId, $eventType, 'payments_ledger_reference_missing', 'The billing attempt has no linked Payments ledger record.');
        }
        $payment = Payment::query()->find($ledgerId);
        if (! $payment instanceof Payment) {
            return $this->review($attempt, $eventId, $eventType, 'payments_ledger_record_missing', 'The linked Payments ledger record could not be found.');
        }
        $paymentMetadata = (array) $payment->metadata;
        if ($payment->gateway !== 'stripe'
            || (int) ($paymentMetadata['subscription_billing_attempt_id'] ?? 0) !== (int) $attempt->getKey()
            || strtoupper((string) $payment->currency) !== strtoupper($attempt->currency)) {
            return $this->review($attempt, $eventId, $eventType, 'payments_ledger_reference_mismatch', 'The linked Payments ledger record does not match this subscription billing attempt.');
        }
        $expected = $this->money->ofMinor((int) $attempt->amount_minor, strtoupper($attempt->currency));
        $actual = $this->money->of((string) $payment->amount, strtoupper($attempt->currency));
        if (! $actual->isEqualTo($expected)) {
            return $this->review($attempt, $eventId, $eventType, 'payments_ledger_amount_mismatch', 'The local Payments ledger amount does not match the billing attempt.');
        }
        return $payment;
    }

    private function review(SubscriptionBillingAttempt $attempt, string $eventId, string $eventType, string $code, string $message, array $metadata = []): StripeWebhookResult
    {
        $updated = $this->billing->reconcileVerifiedWebhookReview($attempt, $code, $message, array_merge($metadata, [
            'stripe_event_id' => $eventId,
            'stripe_event_type' => $eventType,
        ]));
        $status = match ($updated->status) {
            'succeeded' => 'duplicate',
            'failed' => 'failed',
            default => 'review_required',
        };
        return new StripeWebhookResult($status, $eventId, $eventType, (int) $attempt->getKey(), $message);
    }

    private function safePayload(string $eventId, string $eventType, array $object, array $metadata): array
    {
        $safeMetadata = [];
        foreach (['subscription_id', 'billing_attempt_id'] as $key) {
            if (isset($metadata[$key]) && is_scalar($metadata[$key])) {
                $safeMetadata[$key] = (string) $metadata[$key];
            }
        }
        $safeObject = array_intersect_key($object, array_flip([
            'id', 'object', 'status', 'amount', 'amount_received', 'currency', 'created',
        ]));
        foreach (['customer', 'payment_method'] as $referenceKey) {
            $reference = $object[$referenceKey] ?? null;
            if (is_array($reference)) {
                $reference = $reference['id'] ?? null;
            }
            if (is_string($reference) && $reference !== '') {
                $safeObject[$referenceKey] = $reference;
            }
        }
        $safeObject['metadata'] = $safeMetadata;
        if (isset($object['last_payment_error']['code']) && is_string($object['last_payment_error']['code'])) {
            $safeObject['last_payment_error'] = ['code' => $object['last_payment_error']['code']];
        }

        return [
            'id' => $eventId,
            'type' => $eventType,
            'data' => ['object' => $safeObject],
        ];
    }
}
