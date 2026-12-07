<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\DTO;

final class StripeWebhookResult
{
    public function __construct(
        public readonly string $status,
        public readonly string $eventId,
        public readonly string $eventType,
        public readonly ?int $billingAttemptId = null,
        public readonly ?string $message = null,
    ) {
    }
}
