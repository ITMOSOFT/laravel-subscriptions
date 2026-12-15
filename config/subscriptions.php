<?php

return [
    'table_prefix' => env('ITMOSOFT_SUBSCRIPTIONS_TABLE_PREFIX', 'itmosoft_'),
    'billing' => [
        'max_attempts' => (int) env('ITMOSOFT_SUBSCRIPTIONS_BILLING_MAX_ATTEMPTS', 5),
        'retry_delay_minutes' => (int) env('ITMOSOFT_SUBSCRIPTIONS_BILLING_RETRY_DELAY_MINUTES', 60),
        'max_retry_delay_minutes' => (int) env('ITMOSOFT_SUBSCRIPTIONS_BILLING_MAX_RETRY_DELAY_MINUTES', 10080),
        'processing_lease_minutes' => (int) env('ITMOSOFT_SUBSCRIPTIONS_BILLING_PROCESSING_LEASE_MINUTES', 10),
    ],
    'webhooks' => [
        'processing_lease_minutes' => (int) env('ITMOSOFT_SUBSCRIPTIONS_WEBHOOK_PROCESSING_LEASE_MINUTES', 5),
    ],
];
