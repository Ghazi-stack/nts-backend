<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * Handling fee of a saved cart shipping rate (the shopper's selected
     * rate, GET web/cart/get/shipping-by-rate):
     *  - handling_fee: the shipping zone handling fee included in
     *    total_charge, in `currency` (the quote's breakdown fee, also when
     *    the zone shows it combined);
     *  - show_handling_fee_separately: the zone's "show separately" setting
     *    of that quote.
     *
     * Copied from the server quote when the rate is saved, so the saved
     * rate's split matches its saved total. Nullable: rows saved before
     * these columns have no recorded fee (read as no fee). Existing rows are
     * unchanged.
     */
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('cart_shipping_rates')) {
            return;
        }

        $schema->table('cart_shipping_rates', function (Blueprint $table) use ($schema) {
            if (!$schema->hasColumn('cart_shipping_rates', 'handling_fee')) {
                $table->decimal('handling_fee', 16, 6)->nullable()->after('total_charge');
            }
            if (!$schema->hasColumn('cart_shipping_rates', 'show_handling_fee_separately')) {
                $table->boolean('show_handling_fee_separately')->nullable()->after('handling_fee');
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('cart_shipping_rates')) {
            return;
        }

        $columns = array_values(array_filter(
            ['handling_fee', 'show_handling_fee_separately'],
            fn (string $column) => $schema->hasColumn('cart_shipping_rates', $column)
        ));
        if ($columns !== []) {
            $schema->table('cart_shipping_rates', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
