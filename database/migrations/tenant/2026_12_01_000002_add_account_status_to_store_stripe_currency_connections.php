<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant: non-secret snapshot of the connected Stripe account's capabilities
 * (charges_enabled, card_payments, country, supported currencies). NULL means
 * not yet verified, which preserves connections made before this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('tenant')->hasColumn('store_stripe_currency_connections', 'account_status')) {
            return;
        }

        Schema::connection('tenant')->table('store_stripe_currency_connections', function (Blueprint $table) {
            $table->json('account_status')->nullable()->after('available_countries');
        });
    }

    public function down(): void
    {
        if (!Schema::connection('tenant')->hasColumn('store_stripe_currency_connections', 'account_status')) {
            return;
        }

        Schema::connection('tenant')->table('store_stripe_currency_connections', function (Blueprint $table) {
            $table->dropColumn('account_status');
        });
    }
};
