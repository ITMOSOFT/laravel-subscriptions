<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\DTO;

use ItmoSoft\Payments\Contracts\GatewayResult;

final class StripeSetupResult
{
    public function __construct(
        public readonly GatewayResult $gatewayResult,
        public readonly ?string $setupIntentId,
    ) {
    }
}
