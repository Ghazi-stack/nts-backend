<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Tenant table: always run against the tenant connection. */
    protected $connection = 'tenant';

    /**
     * The shipping method (shipping_methods.id) a saved cart / draft shipping
     * rate was chosen from. It is the method_id that order-calculate and
     * place-order match against the store's live rates.
     *
     * Nullable and without a foreign key: rows saved before this column have
     * no recorded method, and a method can later be deleted by the merchant.
     * Existing rows are unchanged.
     */
    public function up(): void
    {
        if (Schema::connection('tenant')->hasColumn('cart_shipping_rates', 'shipping_method_id')) {
            return;
        }

        Schema::connection('tenant')->table('cart_shipping_rates', function (Blueprint $table) {
            $table->unsignedBigInteger('shipping_method_id')->nullable()->after('cart_ids');
        });
    }

    public function down(): void
    {
        if (!Schema::connection('tenant')->hasColumn('cart_shipping_rates', 'shipping_method_id')) {
            return;
        }

        Schema::connection('tenant')->table('cart_shipping_rates', function (Blueprint $table) {
            $table->dropColumn('shipping_method_id');
        });
    }
};
