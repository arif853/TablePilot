<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('payment_sslcommerz_enabled')->default(false);
            $table->text('payment_sslcommerz_store_id')->nullable();
            $table->text('payment_sslcommerz_store_password')->nullable();
            $table->boolean('payment_sslcommerz_sandbox')->default(true);

            $table->boolean('payment_bkash_enabled')->default(false);
            $table->text('payment_bkash_app_key')->nullable();
            $table->text('payment_bkash_app_secret')->nullable();
            $table->text('payment_bkash_username')->nullable();
            $table->text('payment_bkash_password')->nullable();
            $table->boolean('payment_bkash_sandbox')->default(true);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('gateway_payment_id')->nullable()->after('payment_gateway');
            $table->string('gateway_transaction_reference')->nullable()->after('gateway_payment_id');
            $table->index(['payment_gateway', 'gateway_payment_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['payment_gateway', 'gateway_payment_id']);
            $table->dropColumn(['gateway_payment_id', 'gateway_transaction_reference']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn([
                'payment_sslcommerz_enabled',
                'payment_sslcommerz_store_id',
                'payment_sslcommerz_store_password',
                'payment_sslcommerz_sandbox',
                'payment_bkash_enabled',
                'payment_bkash_app_key',
                'payment_bkash_app_secret',
                'payment_bkash_username',
                'payment_bkash_password',
                'payment_bkash_sandbox',
            ]);
        });
    }
};
