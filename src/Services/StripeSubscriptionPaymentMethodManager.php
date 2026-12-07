<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Services;

use Illuminate\Support\Facades\DB;
use ItmoSoft\Payments\Contracts\GatewayResult;
use ItmoSoft\Payments\Contracts\PaymentGatewayResolver;
use ItmoSoft\Subscriptions\DTO\StripeSetupResult;
use ItmoSoft\Subscriptions\Models\Subscription;
use InvalidArgumentException;
use LogicException;

/**
 * Owns the subscription-facing Stripe saved-payment-method lifecycle.
 *
 * Payment-method references are only written after a verified SetupIntent webhook
 * and a server-side PaymentMethod retrieval confirms customer ownership.
 */
final class StripeSubscriptionPaymentMethodManager
{
    public function __construct(
        private readonly PaymentGatewayResolver $gateways,
    ) {
    }

    /**
     * Start an off-session card setup. The customer is always taken from the
     * persisted subscription, never from browser input.
     */
    public function beginSetup(Subscription $subscription, array $options = []): StripeSetupResult
    {
        $subscription = $this->persistedSubscription($subscription);
        $customer = $subscription->provider_customer_reference;

        if ($subscription->provider !== null && $subscription->provider !== 'stripe') {
            throw new InvalidArgumentException('This subscription is configured for a different payment provider.');
        }
        if (! is_string($customer) || trim($customer) === '') {
            throw new LogicException('A Stripe customer must be created and saved before setting up a payment method.');
        }

        $payload = [
            'customer' => $customer,
            'usage' => 'off_session',
            'payment_method_types' => ['card'],
            'metadata' => ['subscription_id' => (string) $subscription->getKey()],
        ];

        foreach (['description', 'return_url', 'idempotency_key'] as $key) {
            if (isset($options[$key])) {
                if (! is_string($options[$key]) || trim($options[$key]) === '') {
                    throw new InvalidArgumentException("Stripe SetupIntent option [{$key}] must be a non-empty string.");
                }
                $payload[$key] = $options[$key];
            }
        }

        $gateway = $this->stripeGateway();
        $result = $gateway->createSetupIntent($payload);

        if (! $result instanceof GatewayResult || ! $result->successful) {
            throw new LogicException('Stripe did not create the SetupIntent successfully.');
        }

        $setupIntentId = $result->gatewayReference ?? ($result->data['id'] ?? null);
        if (! is_string($setupIntentId) || ! preg_match('/^seti_[A-Za-z0-9]+$/', $setupIntentId)) {
            throw new LogicException('Stripe returned a SetupIntent without a valid identifier.');
        }

        DB::transaction(function () use ($subscription, $setupIntentId): void {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
            $metadata = (array) $locked->metadata;
            $metadata['stripe_pending_setup_intent_id'] = $setupIntentId;
            $locked->forceFill([
                'provider' => 'stripe',
                'metadata' => $metadata,
            ])->save();
        });

        return new StripeSetupResult($result, $setupIntentId);
    }

    /** Return the provider's attached methods for this subscription's customer. */
    public function listSavedPaymentMethods(Subscription $subscription, int $limit = 100): GatewayResult
    {
        $subscription = $this->persistedSubscription($subscription);
        $customer = $this->customerReference($subscription);

        return $this->stripeGateway()->listPaymentMethods([
            'customer' => $customer,
            'type' => 'card',
            'limit' => $limit,
        ]);
    }

    /**
     * Detach only the currently saved method after verifying its Stripe customer.
     * The browser cannot detach an arbitrary PaymentMethod belonging to another user.
     */
    public function removeSavedPaymentMethod(Subscription $subscription, string $paymentMethodId): GatewayResult
    {
        $subscription = $this->persistedSubscription($subscription);
        $customer = $this->customerReference($subscription);
        $paymentMethodId = $this->safePaymentMethodId($paymentMethodId);

        if ($subscription->provider_payment_method_reference !== $paymentMethodId) {
            throw new InvalidArgumentException('The requested PaymentMethod is not the one saved on this subscription.');
        }

        $gateway = $this->stripeGateway();
        $retrieved = $gateway->retrievePaymentMethod(['payment_method_id' => $paymentMethodId]);
        $this->assertPaymentMethodCustomer($retrieved, $customer, $paymentMethodId);

        $detached = $gateway->detachPaymentMethod(['payment_method_id' => $paymentMethodId]);
        if (! $detached instanceof GatewayResult || ! $detached->successful) {
            throw new LogicException('Stripe did not confirm detaching the saved PaymentMethod.');
        }

        DB::transaction(function () use ($subscription, $paymentMethodId): void {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
            if ($locked->provider_payment_method_reference === $paymentMethodId) {
                $locked->forceFill(['provider_payment_method_reference' => null])->save();
            }
        });

        return $detached;
    }

    /** Cancel a pending setup flow without changing the currently saved method. */
    public function cancelPendingSetup(Subscription $subscription): GatewayResult
    {
        $subscription = $this->persistedSubscription($subscription);
        $pendingId = (array) $subscription->metadata;
        $pendingId = $pendingId['stripe_pending_setup_intent_id'] ?? null;

        if (! is_string($pendingId) || ! preg_match('/^seti_[A-Za-z0-9]+$/', $pendingId)) {
            throw new LogicException('This subscription has no pending Stripe SetupIntent.');
        }

        $result = $this->stripeGateway()->cancelSetupIntent(['setup_intent_id' => $pendingId]);
        if ($result instanceof GatewayResult && $result->successful) {
            DB::transaction(function () use ($subscription, $pendingId): void {
                $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
                $metadata = (array) $locked->metadata;
                if (($metadata['stripe_pending_setup_intent_id'] ?? null) === $pendingId) {
                    unset($metadata['stripe_pending_setup_intent_id']);
                    $locked->forceFill(['metadata' => $metadata])->save();
                }
            });
        }

        return $result;
    }

    /** @internal Used by the verified webhook handler after server-side retrieval. */
    public function confirmSetupFromWebhook(
        Subscription $subscription,
        string $setupIntentId,
        string $customerId,
        string $paymentMethodId,
        array $paymentMethod,
    ): bool {
        $subscriptionId = (int) $subscription->getKey();

        return DB::transaction(function () use ($subscriptionId, $setupIntentId, $customerId, $paymentMethodId, $paymentMethod): bool {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscriptionId);
            $metadata = (array) $locked->metadata;

            if (($metadata['stripe_pending_setup_intent_id'] ?? null) !== $setupIntentId
                || $locked->provider_customer_reference !== $customerId
                || ($paymentMethod['customer'] ?? null) !== $customerId
                || ($paymentMethod['id'] ?? null) !== $paymentMethodId
                || ($paymentMethod['type'] ?? null) !== 'card') {
                return false;
            }

            unset($metadata['stripe_pending_setup_intent_id']);
            $locked->forceFill([
                'provider' => 'stripe',
                'provider_payment_method_reference' => $paymentMethodId,
                'metadata' => $metadata,
            ])->save();

            return true;
        });
    }

    /** @internal Clear a matching pending SetupIntent after a verified setup failure. */
    public function failPendingSetup(Subscription $subscription, string $setupIntentId): bool
    {
        return DB::transaction(function () use ($subscription, $setupIntentId): bool {
            $locked = Subscription::query()->lockForUpdate()->findOrFail($subscription->getKey());
            $metadata = (array) $locked->metadata;
            if (($metadata['stripe_pending_setup_intent_id'] ?? null) !== $setupIntentId) {
                return false;
            }
            unset($metadata['stripe_pending_setup_intent_id']);
            $locked->forceFill(['metadata' => $metadata])->save();

            return true;
        });
    }

    private function stripeGateway(): object
    {
        $gateway = $this->gateways->driver('stripe');

        foreach (['createSetupIntent', 'retrieveSetupIntent', 'cancelSetupIntent', 'listPaymentMethods', 'retrievePaymentMethod', 'detachPaymentMethod'] as $method) {
            if (! method_exists($gateway, $method)) {
                throw new LogicException("The configured Stripe gateway does not support [{$method}]. Apply the Payments Phase 6A patch first.");
            }
        }

        return $gateway;
    }

    private function assertPaymentMethodCustomer(GatewayResult $result, string $customer, string $paymentMethodId): void
    {
        $data = $result->data;
        $actualCustomer = $data['customer'] ?? null;
        if (is_array($actualCustomer)) {
            $actualCustomer = $actualCustomer['id'] ?? null;
        }

        if (! $result->successful || ($data['id'] ?? null) !== $paymentMethodId || $actualCustomer !== $customer) {
            throw new InvalidArgumentException('The Stripe PaymentMethod does not belong to this subscription customer.');
        }
    }

    private function customerReference(Subscription $subscription): string
    {
        $customer = $subscription->provider_customer_reference;
        if (! is_string($customer) || trim($customer) === '') {
            throw new LogicException('A Stripe customer must be saved on the subscription.');
        }
        return $customer;
    }

    private function safePaymentMethodId(string $id): string
    {
        if (! preg_match('/^pm_[A-Za-z0-9]+$/', $id)) {
            throw new InvalidArgumentException('Stripe PaymentMethod ID is invalid.');
        }
        return $id;
    }

    private function persistedSubscription(Subscription $subscription): Subscription
    {
        if (! $subscription->exists || $subscription->getKey() === null) {
            throw new InvalidArgumentException('Subscription must be persisted.');
        }
        return Subscription::query()->findOrFail($subscription->getKey());
    }
}
