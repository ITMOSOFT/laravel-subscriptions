<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Services;

use Illuminate\Support\Facades\DB;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Payments\Services\StripeWebhookSignatureVerifier;
use ItmoSoft\Subscriptions\DTO\StripeWebhookResult;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingWebhookEvent;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Verifies Stripe SetupIntent webhooks and binds a saved card to its subscription.
 * Inbox leases prevent two workers from performing the same external retrieval.
 */
final class StripeSubscriptionSetupWebhookHandler
{
    public function __construct(
        private readonly StripeWebhookSignatureVerifier $verifier,
        private readonly SubscriptionBillingManager $billing,
        private readonly StripeSubscriptionPaymentMethodManager $methods,
        private readonly PaymentGatewayResolver $gateways,
    ) {
    }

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
        if (! is_string($eventId) || trim($eventId) === ''
            || ! is_string($eventType) || trim($eventType) === ''
            || ! is_array($object)) {
            throw new InvalidArgumentException('Stripe webhook envelope is missing id, type or data.object.');
        }

        if (! in_array($eventType, ['setup_intent.succeeded', 'setup_intent.setup_failed'], true)) {
            return new StripeWebhookResult('ignored', $eventId, $eventType, null, 'This event is not handled by the subscription SetupIntent handler.');
        }

        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        $subscriptionId = $metadata['subscription_id'] ?? null;
        $subscriptionId = (is_int($subscriptionId) || (is_string($subscriptionId) && ctype_digit($subscriptionId)))
            ? (int) $subscriptionId : null;
        $setupIntentId = $object['id'] ?? null;

        if ($subscriptionId === null || ! is_string($setupIntentId)
            || ! preg_match('/^seti_[A-Za-z0-9]+$/', $setupIntentId)) {
            $this->billing->recordWebhook('stripe', $eventId, $eventType, $this->safePayload($eventId, $eventType, $object), null);
            return new StripeWebhookResult('unmatched', $eventId, $eventType, null, 'SetupIntent metadata or identifier is missing; event retained for reconciliation.');
        }

        $subscription = Subscription::query()->find($subscriptionId);
        $inbox = $this->billing->recordWebhook(
            'stripe',
            $eventId,
            $eventType,
            $this->safePayload($eventId, $eventType, $object),
            null,
        );

        if ($inbox->processed_at !== null) {
            return new StripeWebhookResult('duplicate', $eventId, $eventType, null, 'This Stripe event has already been processed.');
        }

        $token = $this->billing->claimWebhookProcessing($inbox);
        if ($token === null) {
            $fresh = $inbox->fresh();
            return new StripeWebhookResult(
                $fresh?->processed_at !== null ? 'duplicate' : 'processing',
                $eventId,
                $eventType,
                null,
                $fresh?->processed_at !== null
                    ? 'This Stripe event has already been processed.'
                    : 'Another worker currently owns the processing lease for this event.',
            );
        }

        if (! $subscription instanceof Subscription) {
            $this->billing->releaseWebhookProcessing($inbox, $token);
            return new StripeWebhookResult('unmatched', $eventId, $eventType, null, 'The referenced subscription does not exist; event retained for reconciliation.');
        }

        try {
            if ($eventType === 'setup_intent.setup_failed') {
                // Clearing the pending setup and completing its inbox event must
                // commit together. Otherwise a worker crash between the two
                // writes would make a retry appear unmatched and leave the event
                // permanently unprocessed.
                $cleared = DB::transaction(function () use ($subscription, $setupIntentId, $inbox, $token): bool {
                    $cleared = $this->methods->failPendingSetup($subscription, $setupIntentId);

                    if ($cleared && ! $this->billing->completeWebhookProcessing($inbox, $token)) {
                        throw new RuntimeException('The SetupIntent webhook processing lease was lost before completion.');
                    }

                    return $cleared;
                });

                if ($cleared) {
                    return new StripeWebhookResult('failed', $eventId, $eventType, null, 'The pending Stripe payment-method setup failed.');
                }

                $this->billing->releaseWebhookProcessing($inbox, $token);
                return new StripeWebhookResult('unmatched', $eventId, $eventType, null, 'The failed SetupIntent does not match the subscription pending setup.');
            }

            $customer = $this->resourceId($object['customer'] ?? null);
            $paymentMethodId = $this->resourceId($object['payment_method'] ?? null);
            if (($object['status'] ?? null) !== 'succeeded'
                || ($object['usage'] ?? null) !== 'off_session'
                || ! is_string($customer) || ! is_string($paymentMethodId)
                || ! preg_match('/^pm_[A-Za-z0-9]+$/', $paymentMethodId)
                || $customer !== $subscription->provider_customer_reference) {
                $this->completeOrThrow($inbox, $token);
                return new StripeWebhookResult('review_required', $eventId, $eventType, null, 'SetupIntent status, usage, customer or PaymentMethod reference is invalid.');
            }

            // Network I/O stays outside database transactions. The lease prevents
            // another worker from repeating this retrieval until it expires.
            $gateway = $this->gateways->driver('stripe');
            if (! method_exists($gateway, 'retrievePaymentMethod')) {
                throw new RuntimeException('The Stripe gateway does not support retrievePaymentMethod(); apply Payments Phase 6A first.');
            }

            $retrieved = $gateway->retrievePaymentMethod(['payment_method_id' => $paymentMethodId]);
            if (! $retrieved instanceof GatewayResult) {
                throw new RuntimeException('Stripe returned an unsupported PaymentMethod result.');
            }

            $methodData = $retrieved->data;
            $methodCustomer = $this->resourceId($methodData['customer'] ?? null);
            if (! $retrieved->successful
                || ($methodData['id'] ?? null) !== $paymentMethodId
                || $methodCustomer !== $customer
                || ($methodData['type'] ?? null) !== 'card') {
                $this->completeOrThrow($inbox, $token);
                return new StripeWebhookResult('review_required', $eventId, $eventType, null, 'Retrieved Stripe PaymentMethod does not belong to the subscription customer or is not a card.');
            }

            $confirmed = DB::transaction(function () use ($subscription, $setupIntentId, $customer, $paymentMethodId, $methodData, $inbox, $token): bool {
                $confirmed = $this->methods->confirmSetupFromWebhook(
                    $subscription,
                    $setupIntentId,
                    $customer,
                    $paymentMethodId,
                    $methodData,
                );

                if ($confirmed) {
                    if (! $this->billing->completeWebhookProcessing($inbox, $token)) {
                        throw new RuntimeException('The SetupIntent webhook processing lease was lost before completion.');
                    }
                } else {
                    $this->billing->releaseWebhookProcessing($inbox, $token);
                }

                return $confirmed;
            });

            if (! $confirmed) {
                return new StripeWebhookResult('unmatched', $eventId, $eventType, null, 'SetupIntent is not the current pending setup for this subscription; event retained.');
            }

            return new StripeWebhookResult('succeeded', $eventId, $eventType, null, 'Stripe saved payment method was verified and attached to the subscription.');
        } catch (Throwable $exception) {
            $this->billing->releaseWebhookProcessing($inbox, $token);
            throw $exception;
        }
    }

    private function completeOrThrow(SubscriptionBillingWebhookEvent $event, string $token): void
    {
        if (! $this->billing->completeWebhookProcessing($event, $token)) {
            throw new RuntimeException('The SetupIntent webhook processing lease was lost before completion.');
        }
    }

    private function resourceId(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function safePayload(string $eventId, string $eventType, array $object): array
    {
        $safe = array_intersect_key($object, array_flip(['id', 'object', 'status', 'usage', 'created']));
        foreach (['customer', 'payment_method'] as $key) {
            $id = $this->resourceId($object[$key] ?? null);
            if ($id !== null) {
                $safe[$key] = $id;
            }
        }
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
        if (isset($metadata['subscription_id']) && is_scalar($metadata['subscription_id'])) {
            $safe['metadata'] = ['subscription_id' => (string) $metadata['subscription_id']];
        }

        return ['id' => $eventId, 'type' => $eventType, 'data' => ['object' => $safe]];
    }
}
