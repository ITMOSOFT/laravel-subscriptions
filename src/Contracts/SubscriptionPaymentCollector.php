<?php

namespace ItmoSoft\Subscriptions\Contracts;

use ItmoSoft\Subscriptions\DTO\BillingResult;
use ItmoSoft\Subscriptions\Models\Subscription;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingAttempt;

/**
 * Application/provider adapter boundary for collecting a subscription payment.
 * Implementations must pass the attempt idempotency key to the provider and
 * record the resulting payment through itmosoft/laravel-payments before returning.
 */
interface SubscriptionPaymentCollector
{
    /** @param array<string, mixed> $context */
    public function collect(
        Subscription $subscription,
        SubscriptionBillingAttempt $attempt,
        array $context = [],
    ): BillingResult;
}
