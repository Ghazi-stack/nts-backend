<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BigCommerce backorders: a backorder limit per product instead of the
 * store-wide allow_backorders switch, units on backorder counted apart from
 * the stock on hand (products.current_stock), and what was backordered kept
 * on the order.
 *
 * inventory_settings.allow_backorders is no longer read. The column stays, so
 * rolling back restores the earlier behavior.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('products') && !$schema->hasColumn('products', 'backorder_limit')) {
            $schema->table('products', function (Blueprint $table) {
                $table->unsignedInteger('safety_stock')->default(0);
                // null: unlimited. 0: no backorders.
                $table->unsignedInteger('backorder_limit')->nullable()->default(0);
                $table->unsignedInteger('qty_backordered')->default(0);
                // id inside inventory_settings.backorder_messages; null: the default message.
                $table->unsignedInteger('backorder_message_id')->nullable();
                // false: cannot be bought, whatever its stock.
                $table->boolean('inventory_available')->default(true);
            });
            $this->convertStoresAllowingBackorders($schema);
        }

        if ($schema->hasTable('order_items') && !$schema->hasColumn('order_items', 'quantity_backordered')) {
            $schema->table('order_items', function (Blueprint $table) {
                $table->unsignedInteger('quantity_backordered')->default(0);
                $table->string('backorder_message')->nullable();
            });
        }

        if ($schema->hasTable('orders') && !$schema->hasColumn('orders', 'has_backorder')) {
            $schema->table('orders', function (Blueprint $table) {
                // Listed under "On Backorder" until the order is completed.
                $table->boolean('has_backorder')->default(false)->index();
                $table->string('backorder_shipping_expectation_message')->nullable();
            });
        }

        if ($schema->hasTable('inventory_settings') && !$schema->hasColumn('inventory_settings', 'show_pre_order_inventory')) {
            $schema->table('inventory_settings', function (Blueprint $table) {
                $table->boolean('show_pre_order_inventory')->default(false);
            });
        }
    }

    /**
     * Stores that sold below zero keep selling: their tracked products get an
     * unlimited backorder limit, and stock below zero becomes units on
     * backorder (-4 on hand => 0 on hand, 4 backordered).
     */
    private function convertStoresAllowingBackorders($schema): void
    {
        if (!$schema->hasTable('inventory_settings') || !$schema->hasColumn('inventory_settings', 'allow_backorders')) {
            return;
        }

        $tenant = DB::connection('tenant');
        $storeIds = $tenant->table('inventory_settings')->where('allow_backorders', 1)->pluck('store_id')->all();
        foreach ($storeIds as $storeId) {
            $tenant->table('products')->where('store_id', $storeId)->where('track_inventory', 1)
                ->update(['backorder_limit' => null]);
            // Two statements: MySQL uses the new value of a column set
            // earlier in the same UPDATE.
            $tenant->table('products')->where('store_id', $storeId)->where('track_inventory', 1)->where('current_stock', '<', 0)
                ->update(['qty_backordered' => DB::raw('-current_stock')]);
            $tenant->table('products')->where('store_id', $storeId)->where('track_inventory', 1)->where('current_stock', '<', 0)
                ->update(['current_stock' => 0]);
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        if ($schema->hasTable('products') && $schema->hasColumn('products', 'backorder_limit')) {
            // Units on backorder were stock below zero before.
            DB::connection('tenant')->table('products')->where('qty_backordered', '>', 0)
                ->update(['current_stock' => DB::raw('current_stock - qty_backordered')]);
            $schema->table('products', fn (Blueprint $table) => $table->dropColumn(['safety_stock', 'backorder_limit', 'qty_backordered', 'backorder_message_id', 'inventory_available']));
        }
        if ($schema->hasTable('order_items') && $schema->hasColumn('order_items', 'quantity_backordered')) {
            $schema->table('order_items', fn (Blueprint $table) => $table->dropColumn(['quantity_backordered', 'backorder_message']));
        }
        if ($schema->hasTable('orders') && $schema->hasColumn('orders', 'has_backorder')) {
            $schema->table('orders', fn (Blueprint $table) => $table->dropIndex(['has_backorder']));
            $schema->table('orders', fn (Blueprint $table) => $table->dropColumn(['has_backorder', 'backorder_shipping_expectation_message']));
        }
        if ($schema->hasTable('inventory_settings') && $schema->hasColumn('inventory_settings', 'show_pre_order_inventory')) {
            $schema->table('inventory_settings', fn (Blueprint $table) => $table->dropColumn('show_pre_order_inventory'));
        }
    }
};
