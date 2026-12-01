<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * BigCommerce-style display currency on orders.
     *
     * currency_code / currency_symbol / exchange_rate stay the currency the
     * order was charged in. When the shopper picked a display-only currency
     * (transacting currency = default), the order is charged in the default
     * currency and these columns keep the currency the shopper saw.
     * Nullable: existing orders are unaffected.
     */
    public function up(): void
    {
        Schema::connection('tenant')->table('orders', function (Blueprint $table) {
            $table->string('display_currency_code', 3)->nullable()->after('exchange_rate');
            $table->string('display_currency_symbol', 10)->nullable()->after('display_currency_code');
            $table->decimal('display_exchange_rate', 15, 6)->nullable()->after('display_currency_symbol');
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('orders', function (Blueprint $table) {
            $table->dropColumn(['display_currency_code', 'display_currency_symbol', 'display_exchange_rate']);
        });
    }
};
