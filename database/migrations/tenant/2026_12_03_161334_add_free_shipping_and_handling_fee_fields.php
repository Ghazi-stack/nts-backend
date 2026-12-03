<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Shipping Methods table
        Schema::table('shipping_methods', function (Blueprint $table) {
            if (!Schema::hasColumn('shipping_methods', 'use_discounted_subtotal')) {
                $table->boolean('use_discounted_subtotal')->default(false)->after('free_shipping_min_order');
            }
            if (!Schema::hasColumn('shipping_methods', 'exclude_fixed_shipping_products')) {
                $table->boolean('exclude_fixed_shipping_products')->default(false)->after('use_discounted_subtotal');
            }
        });

        // Shipping Zones table
        Schema::table('shipping_zones', function (Blueprint $table) {
            if (!Schema::hasColumn('shipping_zones', 'handling_fee_type')) {
                $table->string('handling_fee_type')->default('none')->after('is_active'); // none | single | per_method
            }
            if (!Schema::hasColumn('shipping_zones', 'handling_fee_amount')) {
                $table->decimal('handling_fee_amount', 10, 2)->nullable()->after('handling_fee_type');
            }
            if (!Schema::hasColumn('shipping_zones', 'handling_fee_amount_type')) {
                $table->string('handling_fee_amount_type')->nullable()->after('handling_fee_amount'); // fixed | percentage
            }
            if (!Schema::hasColumn('shipping_zones', 'show_handling_fee_separately')) {
                $table->boolean('show_handling_fee_separately')->default(false)->after('handling_fee_amount_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->dropColumn(['use_discounted_subtotal', 'exclude_fixed_shipping_products']);
        });

        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->dropColumn([
                'handling_fee_type',
                'handling_fee_amount',
                'handling_fee_amount_type',
                'show_handling_fee_separately',
            ]);
        });
    }
};
