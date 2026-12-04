<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * Currency of a saved cart / draft shipping rate:
     *  - currency:        code of total_charge (the currency the shopper
     *                     selected and was shown);
     *  - charge_total:    the quoted amount in the currency it is charged in;
     *  - charge_currency: that charge currency (the store default for a
     *                     display-only currency, else the same as currency).
     *
     * Nullable: rows saved before these columns have no recorded currency.
     * Existing rows are unchanged.
     */
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('cart_shipping_rates')) {
            return;
        }

        $schema->table('cart_shipping_rates', function (Blueprint $table) use ($schema) {
            if (!$schema->hasColumn('cart_shipping_rates', 'currency')) {
                $table->string('currency', 3)->nullable()->after('total_charge');
            }
            if (!$schema->hasColumn('cart_shipping_rates', 'charge_total')) {
                $table->decimal('charge_total', 15, 4)->nullable()->after('currency');
            }
            if (!$schema->hasColumn('cart_shipping_rates', 'charge_currency')) {
                $table->string('charge_currency', 3)->nullable()->after('charge_total');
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
            ['currency', 'charge_total', 'charge_currency'],
            fn ($column) => $schema->hasColumn('cart_shipping_rates', $column)
        ));
        if ($columns !== []) {
            $schema->table('cart_shipping_rates', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
