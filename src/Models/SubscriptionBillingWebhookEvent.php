<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionBillingWebhookEvent extends Model
{
    protected $guarded = [];

    public function getTable(): string
    {
        return config('subscriptions.table_prefix', 'itmosoft_').'subscription_billing_webhook_events';
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(SubscriptionBillingAttempt::class, 'billing_attempt_id');
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
            'processing_started_at' => 'datetime',
            'processing_attempts' => 'integer',
        ];
    }
}
