<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $table = config('subscriptions.table_prefix', 'itmosoft_').'subscription_billing_webhook_events';

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->timestamp('processing_started_at')->nullable();
            $blueprint->string('processing_token', 64)->nullable();
            $blueprint->unsignedInteger('processing_attempts')->default(0);
        });
    }

    public function down(): void
    {
        $table = config('subscriptions.table_prefix', 'itmosoft_').'subscription_billing_webhook_events';

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropColumn([
                'processing_started_at',
                'processing_token',
                'processing_attempts',
            ]);
        });
    }
};
