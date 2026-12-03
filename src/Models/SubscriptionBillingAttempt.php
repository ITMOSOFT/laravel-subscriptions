<?php

namespace ItmoSoft\Subscriptions\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionBillingAttempt extends Model
{
    protected $guarded = [];

    public function getTable(): string
    {
        return config('subscriptions.table_prefix', 'itmosoft_').'subscription_billing_attempts';
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'attempt_count' => 'integer',
            'processing_started_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'succeeded_at' => 'datetime',
            'subscription_period_advanced_at' => 'datetime',
            'metadata' => 'array',
        ];
    }
}
