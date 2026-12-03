<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $prefix = config('subscriptions.table_prefix', 'itmosoft_');
        Schema::create($prefix.'subscription_billing_webhook_events', function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('billing_attempt_id')->nullable()->constrained($prefix.'subscription_billing_attempts')->nullOnDelete();
            $table->string('provider', 64);
            $table->string('event_id', 191);
            $table->string('event_type', 191);
            $table->json('payload')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'event_id'], 'sub_billing_webhook_provider_event_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('subscriptions.table_prefix', 'itmosoft_').'subscription_billing_webhook_events');
    }
};
