<?php

namespace ItmoSoft\Subscriptions\DTO;

final class BillingResult
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public readonly bool $successful,
        public readonly string $status,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly ?string $paymentReference = null,
        public readonly ?string $gatewayReference = null,
        public readonly ?string $failureCode = null,
        public readonly ?string $message = null,
        public readonly array $metadata = [],
    ) {
    }
}
