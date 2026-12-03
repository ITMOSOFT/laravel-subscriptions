<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $table = config('subscriptions.table_prefix', 'itmosoft_').'subscriptions';
        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->string('provider')->nullable()->index();
            $blueprint->string('provider_customer_reference')->nullable()->index();
            $blueprint->string('provider_subscription_reference')->nullable()->index();
            $blueprint->string('provider_payment_method_reference')->nullable();
        });
    }

    public function down(): void
    {
        $table = config('subscriptions.table_prefix', 'itmosoft_').'subscriptions';
        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->dropIndex(['provider']);
            $blueprint->dropIndex(['provider_customer_reference']);
            $blueprint->dropIndex(['provider_subscription_reference']);
            $blueprint->dropColumn([
                'provider',
                'provider_customer_reference',
                'provider_subscription_reference',
                'provider_payment_method_reference',
            ]);
        });
    }
};
