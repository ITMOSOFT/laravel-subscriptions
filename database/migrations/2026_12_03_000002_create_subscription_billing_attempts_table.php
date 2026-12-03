<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $prefix = config('subscriptions.table_prefix', 'itmosoft_');
        Schema::create($prefix.'subscription_billing_attempts', function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->foreignId('subscription_id')->constrained($prefix.'subscriptions')->cascadeOnDelete();
            $table->string('billing_period_key', 64);
            $table->string('idempotency_key', 128);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 24)->default('pending')->index();
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('payment_reference')->nullable()->index();
            $table->string('gateway_reference')->nullable()->index();
            $table->string('failure_code')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamp('succeeded_at')->nullable();
            $table->timestamp('subscription_period_advanced_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['subscription_id', 'idempotency_key'], 'sub_billing_attempt_idempotency_unique');
            $table->index(['subscription_id', 'billing_period_key']);
            $table->index(['subscription_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('subscriptions.table_prefix', 'itmosoft_').'subscription_billing_attempts');
    }
};
